<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use ZipArchive;

final class BackupService
{
    public const int FORMAT_VERSION = 1;

    /** @var list<string> */
    private const array FILE_DIRECTORIES = [
        'public/images',
        'public/uploads',
        'storage/media-meta',
    ];

    public function __construct(
        private readonly string $basePath,
        private readonly Connection $connection,
        private readonly MySqlDumpService $mysqlDumpService = new MySqlDumpService(),
    ) {}

    /**
     * @return array{
     *     path: string,
     *     filename: string,
     *     format_version: int,
     *     created_at: string,
     *     driver: string,
     *     database: string,
     *     db_only: bool,
     *     tables: int,
     *     rows: int,
     *     files: int,
     *     deleted: list<string>
     * }
     */
    public function create(string $outputDir, ?int $keep = null, bool $includeFiles = true): array
    {
        if ($keep !== null && $keep < 1) {
            throw new InvalidArgumentException('Количество хранимых архивов должно быть положительным числом.');
        }

        $driver = $this->connection->getDriverName();

        if ($driver !== 'mysql' && $driver !== 'sqlite') {
            throw new RuntimeException('Резервное копирование поддерживается только для MySQL и SQLite.');
        }

        $outputPath = $this->resolvePath($outputDir);
        $this->ensureDirectory($outputPath);

        $now = Carbon::now();
        $token = bin2hex(random_bytes(8));
        $tempZipPath = $outputPath . '/.backup-' . $token . '.part';
        $tempDatabasePath = $outputPath . '/.backup-' . $token . ($driver === 'sqlite' ? '.sqlite' : '.sql');
        $databaseEntry = $driver === 'sqlite' ? 'database.sqlite' : 'database.sql';

        try {
            if ($driver === 'sqlite') {
                $stats = $this->snapshotSqlite($tempDatabasePath);
            } else {
                $stats = $this->mysqlDumpService->dump($this->connection->getPdo(), $tempDatabasePath);
            }

            $files = $includeFiles ? $this->collectFiles() : [];

            $zip = new ZipArchive();
            $opened = $zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

            if ($opened !== true) {
                throw new RuntimeException('Не удалось создать ZIP-архив (код ошибки: ' . $opened . ').');
            }

            $closeAttempted = false;

            try {
                if (!$zip->addFile($tempDatabasePath, $databaseEntry)) {
                    throw new RuntimeException('Не удалось добавить базу данных в архив.');
                }

                foreach ($files as $relativePath => $absolutePath) {
                    if (!$zip->addFile($absolutePath, 'files/' . $relativePath)) {
                        throw new RuntimeException('Не удалось добавить файл в архив: ' . $relativePath);
                    }
                }

                $manifest = [
                    'format_version' => self::FORMAT_VERSION,
                    'created_at' => $now->toIso8601String(),
                    'driver' => $driver,
                    'database' => $databaseEntry,
                    'db_only' => !$includeFiles,
                    'tables' => $stats['tables'],
                    'rows' => $stats['rows'],
                    'files' => count($files),
                ];
                $manifestJson = json_encode(
                    $manifest,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                );

                if (!$zip->addFromString('manifest.json', $manifestJson . "\n")) {
                    throw new RuntimeException('Не удалось добавить manifest.json в архив.');
                }

                $closeAttempted = true;

                if (!$zip->close()) {
                    throw new RuntimeException('Не удалось завершить создание ZIP-архива.');
                }
            } finally {
                if (!$closeAttempted) {
                    $zip->close();
                }
            }

            $filename = $this->nextFilename($outputPath, $now);
            $finalPath = $outputPath . '/' . $filename;

            if (!rename($tempZipPath, $finalPath)) {
                throw new RuntimeException('Не удалось сохранить архив: ' . $finalPath);
            }

            $deleted = $keep === null ? [] : $this->rotate($outputPath, $keep);

            return [
                'path' => $finalPath,
                'filename' => $filename,
                'format_version' => self::FORMAT_VERSION,
                'created_at' => $now->toIso8601String(),
                'driver' => $driver,
                'database' => $databaseEntry,
                'db_only' => !$includeFiles,
                'tables' => $stats['tables'],
                'rows' => $stats['rows'],
                'files' => count($files),
                'deleted' => $deleted,
            ];
        } finally {
            if (is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }

            if (is_file($tempDatabasePath)) {
                @unlink($tempDatabasePath);
            }
        }
    }

    /**
     * @return list<string> Имена удалённых архивов.
     */
    public function rotate(string $outputDir, int $keep): array
    {
        if ($keep < 1) {
            throw new InvalidArgumentException('Количество хранимых архивов должно быть положительным числом.');
        }

        $outputPath = $this->resolvePath($outputDir);
        $files = glob($outputPath . '/backup-*.zip') ?: [];
        $files = array_values(array_filter($files, static fn(string $path): bool => is_file($path)));

        usort($files, static function (string $a, string $b): int {
            $timeA = filemtime($a) ?: 0;
            $timeB = filemtime($b) ?: 0;

            return [$timeA, basename($a)] <=> [$timeB, basename($b)];
        });

        $toDelete = count($files) - $keep;
        $deleted = [];

        if ($toDelete <= 0) {
            return [];
        }

        for ($i = 0; $i < $toDelete; ++$i) {
            $path = $files[$i];

            if (!unlink($path)) {
                throw new RuntimeException('Не удалось удалить старый архив: ' . $path);
            }

            $deleted[] = basename($path);
        }

        return $deleted;
    }

    /**
     * @return array{tables: int, rows: int}
     */
    private function snapshotSqlite(string $snapshotPath): array
    {
        $pdo = $this->connection->getPdo();
        $quotedPath = "'" . str_replace("'", "''", $snapshotPath) . "'";
        $pdo->exec('VACUUM INTO ' . $quotedPath);

        $snapshot = new PDO('sqlite:' . $snapshotPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $tables = $snapshot->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        )->fetchAll(PDO::FETCH_COLUMN);

        $rows = 0;

        foreach ($tables as $table) {
            $quotedTable = '"' . str_replace('"', '""', (string) $table) . '"';
            $rows += (int) $snapshot->query('SELECT COUNT(*) FROM ' . $quotedTable)->fetchColumn();
        }

        $snapshot = null;

        return [
            'tables' => count($tables),
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, string> Относительный путь → абсолютный путь.
     */
    private function collectFiles(): array
    {
        $files = [];

        foreach (self::FILE_DIRECTORIES as $directory) {
            $root = rtrim($this->basePath, '/\\') . '/' . $directory;

            if (!is_dir($root) || is_link($root)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    static fn(\SplFileInfo $file): bool => !$file->isLink(),
                ),
                \RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                    continue;
                }

                $absolutePath = $file->getPathname();
                $relativePath = ltrim(str_replace('\\', '/', substr($absolutePath, strlen($this->basePath))), '/');

                if ($relativePath === '') {
                    continue;
                }

                $files[$relativePath] = $absolutePath;
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    private function nextFilename(string $outputPath, Carbon $now): string
    {
        $base = 'backup-' . $now->format('Ymd-His');
        $filename = $base . '.zip';
        $counter = 2;

        while (is_file($outputPath . '/' . $filename)) {
            $filename = $base . '-' . $counter . '.zip';
            ++$counter;
        }

        return $filename;
    }

    private function resolvePath(string $path): string
    {
        $path = trim($path);

        if ($path === '') {
            throw new InvalidArgumentException('Не указан каталог для резервных копий.');
        }

        if (str_starts_with($path, '/')) {
            return rtrim($path, '/');
        }

        return rtrim($this->basePath, '/\\') . '/' . trim($path, '/');
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0o775, true) && !is_dir($path)) {
            throw new RuntimeException('Не удалось создать каталог резервных копий: ' . $path);
        }

        if (!is_writable($path)) {
            throw new RuntimeException('Каталог резервных копий недоступен для записи: ' . $path);
        }
    }
}
