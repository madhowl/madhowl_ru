<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\User;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class BackupCommandTest extends TestCase
{
    private string $tempDir;
    private string $databasePath;
    private string $outputDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mvc-backup-cli-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
        $this->databasePath = $this->tempDir . '/blog.sqlite';
        $this->outputDir = $this->tempDir . '/backups';
        touch($this->databasePath);

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);

        User::query()->create([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testCommandCreatesQuietDbOnlyBackup(): void
    {
        $result = $this->runCommand([
            '--output=' . $this->outputDir,
            '--keep=2',
            '--db-only',
            '--quiet',
        ]);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['output']);

        $archives = glob($this->outputDir . '/backup-*.zip') ?: [];
        self::assertCount(1, $archives);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archives[0]));
        self::assertSame(2, $zip->numFiles);
        self::assertNotFalse($zip->locateName('database.sqlite'));
        self::assertNotFalse($zip->locateName('manifest.json'));

        $manifestJson = $zip->getFromName('manifest.json');
        self::assertIsString($manifestJson);
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('sqlite', $manifest['driver']);
        self::assertTrue($manifest['db_only']);
        self::assertSame(1, $manifest['rows']);
        $zip->close();
    }

    public function testCommandPrintsSummaryAndRotatesArchives(): void
    {
        mkdir($this->outputDir, 0o775, true);
        file_put_contents($this->outputDir . '/backup-20250101-000000.zip', 'old-1');
        file_put_contents($this->outputDir . '/backup-20250102-000000.zip', 'old-2');

        $result = $this->runCommand([
            '--output=' . $this->outputDir,
            '--keep=1',
            '--db-only',
        ]);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Бэкап создан:', $result['output']);
        self::assertStringContainsString('Драйвер БД: sqlite', $result['output']);
        self::assertStringContainsString('Удалено старых архивов: 2', $result['output']);
        self::assertCount(1, glob($this->outputDir . '/backup-*.zip') ?: []);
    }

    public function testCommandUsesBackupDirFromEnvironment(): void
    {
        $result = $this->runCommand(
            ['--db-only', '--quiet'],
            ['BACKUP_DIR' => $this->outputDir],
        );

        self::assertSame(0, $result['exit']);
        self::assertCount(1, glob($this->outputDir . '/backup-*.zip') ?: []);
    }

    public function testCommandWritesSuccessTaskStatusMarkerWithoutSecrets(): void
    {
        $result = $this->runCommand([
            '--output=' . $this->outputDir,
            '--db-only',
            '--quiet',
        ]);

        self::assertSame(0, $result['exit']);

        $markerPath = $this->tempDir . '/task-status/backup.json';
        self::assertFileExists($markerPath);
        $raw = (string) file_get_contents($markerPath);
        $marker = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('backup', $marker['task']);
        self::assertSame('success', $marker['status']);
        self::assertStringContainsString('Архив создан: таблиц 14, строк 1, файлов 0.', $marker['message']);
        self::assertNotSame('', $marker['started_at']);
        self::assertNotSame('', $marker['finished_at']);
        self::assertStringNotContainsString('secret123', $raw);
        self::assertStringNotContainsString('password_hash', $raw);
        self::assertSame([], glob($this->tempDir . '/task-status/.*.tmp') ?: []);
    }

    public function testCommandFailureWritesErrorTaskStatusMarker(): void
    {
        $result = $this->runCommand(
            ['--output=' . $this->outputDir, '--db-only', '--quiet'],
            ['DB_CONNECTION' => 'unknown'],
        );

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Ошибка резервного копирования', $result['output']);

        $markerPath = $this->tempDir . '/task-status/backup.json';
        self::assertFileExists($markerPath);
        $marker = json_decode((string) file_get_contents($markerPath), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('backup', $marker['task']);
        self::assertSame('error', $marker['status']);
        self::assertStringContainsString('Unsupported DB driver: unknown', $marker['message']);

        $logFiles = glob($this->tempDir . '/logs/app-*.log') ?: [];
        self::assertCount(1, $logFiles);
        $logRaw = (string) file_get_contents($logFiles[0]);
        $logEntry = json_decode(trim($logRaw), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('error', $logEntry['level']);
        self::assertStringContainsString('Ошибка резервного копирования: Unsupported DB driver: unknown', $logEntry['message']);
        self::assertStringNotContainsString('secret123', $logRaw);
    }

    public function testCommandHelpAndInvalidOptionsDoNotWriteTaskStatusMarker(): void
    {
        $help = $this->runCommand(['--help']);
        self::assertSame(0, $help['exit']);
        self::assertFileDoesNotExist($this->tempDir . '/task-status/backup.json');

        $invalid = $this->runCommand(['--keep=0', '--db-only']);
        self::assertSame(1, $invalid['exit']);
        self::assertFileDoesNotExist($this->tempDir . '/task-status/backup.json');
    }

    public function testCommandHelpAndInvalidOptions(): void
    {
        $help = $this->runCommand(['--help']);
        self::assertSame(0, $help['exit']);
        self::assertStringContainsString('Использование: php bin/backup.php', $help['output']);

        $invalid = $this->runCommand(['--keep=0', '--db-only']);
        self::assertSame(1, $invalid['exit']);
        self::assertStringContainsString('целым числом больше нуля', $invalid['output']);

        $emptyOutput = $this->runCommand(['--output=', '--db-only']);
        self::assertSame(1, $emptyOutput['exit']);
        self::assertStringContainsString('Укажите каталог резервных копий', $emptyOutput['output']);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $args, array $env = []): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/backup.php'], $args);
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            $env + [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $this->databasePath,
                'TASK_STATUS_DIR' => $this->tempDir . '/task-status',
                'LOG_DIR' => $this->tempDir . '/logs',
                'PATH' => (string) getenv('PATH'),
            ],
        );

        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'output' => trim((string) $stdout . "\n" . (string) $stderr),
        ];
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
