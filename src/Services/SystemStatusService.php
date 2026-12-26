<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Repositories\SystemStatusRepository;
use Illuminate\Support\Carbon;

final class SystemStatusService
{
    private const array EXTENSIONS = [
        ['name' => 'PDO', 'extension' => 'pdo', 'required' => true, 'hint' => 'Работа с базой данных через PDO.'],
        ['name' => 'PDO MySQL', 'extension' => 'pdo_mysql', 'required' => false, 'hint' => 'Драйвер для подключения к MySQL.'],
        ['name' => 'PDO SQLite', 'extension' => 'pdo_sqlite', 'required' => false, 'hint' => 'Драйвер для подключения к SQLite.'],
        ['name' => 'DOM', 'extension' => 'dom', 'required' => true, 'hint' => 'Санитайзер HTML-контента.'],
        ['name' => 'ZIP', 'extension' => 'zip', 'required' => true, 'hint' => 'Архивы резервных копий.'],
        ['name' => 'GD', 'extension' => 'gd', 'required' => true, 'hint' => 'Обложки и превью изображений.'],
        ['name' => 'fileinfo', 'extension' => 'fileinfo', 'required' => true, 'hint' => 'Проверка MIME-типа загрузок.'],
        ['name' => 'mbstring', 'extension' => 'mbstring', 'required' => true, 'hint' => 'Работа со строками UTF-8.'],
        ['name' => 'session', 'extension' => 'session', 'required' => true, 'hint' => 'Авторизация и сессии.'],
        ['name' => 'json', 'extension' => 'json', 'required' => true, 'hint' => 'Настройки, медиатека и статусы задач.'],
        ['name' => 'EXIF', 'extension' => 'exif', 'required' => false, 'hint' => 'Поворот JPEG-превью по EXIF.'],
    ];

    private const array MEDIA_DIRECTORIES = [
        ['key' => 'covers', 'label' => 'Обложки статей и книг', 'path' => 'public/images/posts'],
        ['key' => 'editor', 'label' => 'Изображения статей', 'path' => 'public/uploads/editor'],
        ['key' => 'thumbs', 'label' => 'Превью медиатеки', 'path' => 'public/uploads/thumbs'],
        ['key' => 'meta', 'label' => 'Метаданные медиатеки', 'path' => 'storage/media-meta'],
        ['key' => 'trash', 'label' => 'Корзина медиатеки', 'path' => 'storage/trash/media'],
    ];

    private const array PERMISSION_DIRECTORIES = [
        ['label' => 'storage', 'path' => 'storage'],
        ['label' => 'Кэш', 'path' => 'storage/cache'],
        ['label' => 'Кэш Twig', 'path' => 'storage/cache/twig'],
        ['label' => 'Статусы cron', 'path' => 'storage/cache/task-status'],
        ['label' => 'Логи', 'path' => 'storage/logs'],
        ['label' => 'Метаданные медиатеки', 'path' => 'storage/media-meta'],
        ['label' => 'Корзина медиатеки', 'path' => 'storage/trash'],
        ['label' => 'Обложки', 'path' => 'public/images/posts'],
        ['label' => 'Изображения статей', 'path' => 'public/uploads/editor'],
        ['label' => 'Превью медиатеки', 'path' => 'public/uploads/thumbs'],
    ];

    public function __construct(
        private readonly string $basePath,
        private readonly SystemStatusRepository $repository,
        private readonly TaskStatusService $taskStatusService,
        private readonly ?string $backupDirectory = null,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $extensions = $this->extensions();
        $missingRequired = count(array_filter(
            $extensions,
            static fn(array $extension): bool => $extension['required'] && !$extension['loaded'],
        ));
        $databaseDriver = $this->repository->driver();
        $databaseSize = $this->repository->databaseSizeBytes();
        $backups = $this->backups();
        $permissions = $this->permissions();
        $permissionProblems = count(array_filter(
            $permissions,
            static fn(array $permission): bool => !$permission['ok'],
        ));

        return [
            'php' => [
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'memory_limit' => (string) (ini_get('memory_limit') ?: '—'),
                'extensions' => $extensions,
                'missing_required' => $missingRequired,
            ],
            'database' => [
                'driver' => $databaseDriver,
                'driver_label' => match ($databaseDriver) {
                    'mysql' => 'MySQL',
                    'sqlite' => 'SQLite',
                    default => $databaseDriver,
                },
                'name' => $this->repository->databaseName(),
                'size_bytes' => $databaseSize,
                'size' => $databaseSize === null ? 'н/д' : $this->formatBytes($databaseSize),
            ],
            'disk' => $this->disk(),
            'media' => $this->media(),
            'backups' => $backups,
            'tasks' => $this->tasks(),
            'permissions' => $permissions,
            'permission_problems' => $permissionProblems,
            'twig_cache' => $this->twigCache(),
            'logs' => $this->logs(),
        ];
    }

    public function clearTwigCache(): int
    {
        $root = $this->basePath . '/storage/cache/twig';

        if (!is_dir($root) || is_link($root)) {
            return 0;
        }

        $entries = @scandir($root);

        if ($entries === false) {
            return 0;
        }

        $deleted = 0;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->removePath($root . '/' . $entry, $deleted);
        }

        return $deleted;
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 Б';
        }

        if ($bytes < 1024) {
            return $bytes . ' Б';
        }

        $units = ['КБ', 'МБ', 'ГБ', 'ТБ'];
        $value = $bytes / 1024;
        $unitIndex = 0;

        while ($value >= 1024 && $unitIndex < count($units) - 1) {
            $value /= 1024;
            ++$unitIndex;
        }

        $decimals = $value >= 100 ? 0 : 1;
        $formatted = number_format($value, $decimals, ',', ' ');

        if (str_ends_with($formatted, ',0')) {
            $formatted = substr($formatted, 0, -2);
        }

        return $formatted . ' ' . $units[$unitIndex];
    }

    /**
     * @return list<array{
     *     name: string,
     *     extension: string,
     *     loaded: bool,
     *     required: bool,
     *     hint: string
     * }>
     */
    private function extensions(): array
    {
        $items = [];

        foreach (self::EXTENSIONS as $definition) {
            $items[] = [
                'name' => $definition['name'],
                'extension' => $definition['extension'],
                'loaded' => extension_loaded($definition['extension']),
                'required' => $definition['required'],
                'hint' => $definition['hint'],
            ];
        }

        return $items;
    }

    /**
     * @return array{
     *     available: bool,
     *     free_bytes: int|null,
     *     total_bytes: int|null,
     *     free: string,
     *     total: string,
     *     used_percent: int|null
     * }
     */
    private function disk(): array
    {
        $free = @disk_free_space($this->basePath);
        $total = @disk_total_space($this->basePath);
        $freeBytes = is_float($free) ? (int) $free : null;
        $totalBytes = is_float($total) ? (int) $total : null;
        $usedPercent = null;

        if ($freeBytes !== null && $totalBytes !== null && $totalBytes > 0) {
            $usedPercent = (int) round((($totalBytes - $freeBytes) / $totalBytes) * 100);
            $usedPercent = max(0, min(100, $usedPercent));
        }

        return [
            'available' => $freeBytes !== null && $totalBytes !== null,
            'free_bytes' => $freeBytes,
            'total_bytes' => $totalBytes,
            'free' => $freeBytes === null ? 'н/д' : $this->formatBytes($freeBytes),
            'total' => $totalBytes === null ? 'н/д' : $this->formatBytes($totalBytes),
            'used_percent' => $usedPercent,
        ];
    }

    /**
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total_files: int,
     *     total_bytes: int,
     *     total_size: string
     * }
     */
    private function media(): array
    {
        $items = [];
        $totalFiles = 0;
        $totalBytes = 0;

        foreach (self::MEDIA_DIRECTORIES as $directory) {
            $stats = $this->directoryStats($this->basePath . '/' . $directory['path']);
            $items[] = [
                'key' => $directory['key'],
                'label' => $directory['label'],
                'path' => $directory['path'],
                'files' => $stats['files'],
                'bytes' => $stats['bytes'],
                'size' => $this->formatBytes($stats['bytes']),
            ];
            $totalFiles += $stats['files'];
            $totalBytes += $stats['bytes'];
        }

        return [
            'items' => $items,
            'total_files' => $totalFiles,
            'total_bytes' => $totalBytes,
            'total_size' => $this->formatBytes($totalBytes),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function backups(): array
    {
        $directory = $this->resolveBackupDirectory();
        $exists = is_dir($directory) && !is_link($directory);
        $files = [];

        if ($exists) {
            foreach (glob($directory . '/backup-*.zip') ?: [] as $path) {
                if (!is_file($path) || is_link($path)) {
                    continue;
                }

                $size = @filesize($path);
                $modified = @filemtime($path);

                if ($size === false || $modified === false) {
                    continue;
                }

                $files[] = [
                    'name' => basename($path),
                    'bytes' => $size,
                    'modified_timestamp' => $modified,
                ];
            }
        }

        usort($files, static fn(array $left, array $right): int => [$right['modified_timestamp'], $right['name']]
            <=> [$left['modified_timestamp'], $left['name']]);

        $totalBytes = array_sum(array_column($files, 'bytes'));
        $items = [];

        foreach (array_slice($files, 0, 5) as $file) {
            $modifiedAt = Carbon::createFromTimestamp($file['modified_timestamp']);
            $items[] = [
                'name' => $file['name'],
                'bytes' => $file['bytes'],
                'size' => $this->formatBytes($file['bytes']),
                'modified_at' => $modifiedAt->format('d.m.Y H:i:s'),
                'modified_at_iso' => $modifiedAt->toIso8601String(),
            ];
        }

        return [
            'directory' => $this->displayPath($directory),
            'exists' => $exists,
            'writable' => $exists && is_writable($directory),
            'files' => count($files),
            'total_bytes' => $totalBytes,
            'total_size' => $this->formatBytes($totalBytes),
            'latest' => $items[0] ?? null,
            'items' => $items,
            'more' => max(0, count($files) - count($items)),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function tasks(): array
    {
        $definitions = [
            TaskStatusService::TASK_BACKUP => [
                'label' => 'Резервное копирование',
                'description' => 'Архив базы данных и файлов, ротация старых копий.',
                'command' => 'php bin/backup.php --quiet',
            ],
            TaskStatusService::TASK_CLEANUP_MEDIA_TRASH => [
                'label' => 'Очистка корзины медиатеки',
                'description' => 'Удаление файлов старше 7 дней из корзины медиатеки.',
                'command' => 'php bin/cleanup-media-trash.php',
            ],
            TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS => [
                'label' => 'Очистка журнала действий',
                'description' => 'Удаление записей журнала действий старше 90 дней.',
                'command' => 'php bin/cleanup-admin-actions.php',
            ],
            TaskStatusService::TASK_SYSTEM_CHECK => [
                'label' => 'Системная проверка',
                'description' => 'Снимок состояния системы для истории и динамики на дашборде.',
                'command' => 'php bin/system-check.php --quiet',
            ],
        ];

        $tasks = [];

        foreach ($definitions as $key => $definition) {
            $record = $this->taskStatusService->get($key);
            $status = $record['status'] ?? 'never';

            $tasks[] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'command' => $definition['command'],
                'status' => $status,
                'status_label' => match ($status) {
                    TaskStatusService::STATUS_SUCCESS => 'Успешно',
                    TaskStatusService::STATUS_ERROR => 'Ошибка',
                    default => 'Нет данных',
                },
                'status_class' => match ($status) {
                    TaskStatusService::STATUS_SUCCESS => 'success',
                    TaskStatusService::STATUS_ERROR => 'danger',
                    default => 'secondary',
                },
                'message' => $record['message'] ?? '',
                'started_at' => $record['started_at'] ?? '',
                'finished_at' => $record['finished_at'] ?? '',
                'started_at_formatted' => $this->formatDateTime($record['started_at'] ?? null),
                'finished_at_formatted' => $this->formatDateTime($record['finished_at'] ?? null),
            ];
        }

        return $tasks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function permissions(): array
    {
        $permissions = [];

        foreach (self::PERMISSION_DIRECTORIES as $directory) {
            $path = trim($directory['path'], '/');
            $permissions[] = $this->permission(
                $directory['label'],
                $path,
                $this->basePath . '/' . $path,
                true,
            );
        }

        $backupDirectory = $this->resolveBackupDirectory();
        $permissions[] = $this->permission(
            'Резервные копии',
            $this->displayPath($backupDirectory),
            $backupDirectory,
            true,
        );
        $permissions[] = $this->permission(
            '.env',
            '.env',
            $this->basePath . '/.env',
            false,
        );

        return $permissions;
    }

    /**
     * @return array{
     *     directory: string,
     *     retention_days: int,
     *     files: int,
     *     bytes: int,
     *     total_size: string,
     *     errors: list<array<string, mixed>>
     * }
     */
    private function logs(): array
    {
        $logger = $this->logger ?? new Logger($this->basePath);
        $directory = $logger->directory();
        $stats = $this->directoryStats($directory);
        $errors = [];

        foreach ($logger->recentErrors(20) as $entry) {
            if ($entry['file'] !== '') {
                $entry['file'] = $this->displayPath($entry['file']);
            }

            if ($entry['trace'] !== '') {
                $entry['trace'] = str_replace(
                    [$this->basePath . '/', $this->basePath . '\\'],
                    '',
                    $entry['trace'],
                );
            }

            $errors[] = $entry;
        }

        return [
            'directory' => $this->displayPath($directory),
            'retention_days' => $logger->retentionDays(),
            'files' => $stats['files'],
            'bytes' => $stats['bytes'],
            'total_size' => $this->formatBytes($stats['bytes']),
            'errors' => $errors,
        ];
    }

    /**
     * @return array{path: string, exists: bool, writable: bool, files: int, bytes: int, size: string}
     */
    private function twigCache(): array
    {
        $path = $this->basePath . '/storage/cache/twig';
        $stats = $this->directoryStats($path);

        return [
            'path' => 'storage/cache/twig',
            'exists' => is_dir($path) && !is_link($path),
            'writable' => is_dir($path) && !is_link($path) && is_writable($path),
            'files' => $stats['files'],
            'bytes' => $stats['bytes'],
            'size' => $this->formatBytes($stats['bytes']),
        ];
    }

    /**
     * @return array{label: string, path: string, exists: bool, writable: bool, ok: bool, status_label: string}
     */
    private function permission(string $label, string $path, string $absolutePath, bool $directory): array
    {
        $exists = $directory
            ? is_dir($absolutePath) && !is_link($absolutePath)
            : is_file($absolutePath);
        $writable = $exists && is_writable($absolutePath);
        $ok = $exists && $writable;

        return [
            'label' => $label,
            'path' => $path,
            'exists' => $exists,
            'writable' => $writable,
            'ok' => $ok,
            'status_label' => $ok ? 'Доступен для записи' : ($exists ? 'Нет прав на запись' : 'Не найден'),
        ];
    }

    /**
     * @return array{files: int, bytes: int}
     */
    private function directoryStats(string $directory): array
    {
        if (!is_dir($directory) || is_link($directory)) {
            return ['files' => 0, 'bytes' => 0];
        }

        $files = 0;
        $bytes = 0;
        $this->scanDirectory($directory, $files, $bytes);

        return ['files' => $files, 'bytes' => $bytes];
    }

    private function scanDirectory(string $directory, int &$files, int &$bytes): void
    {
        $entries = @scandir($directory);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (is_link($path)) {
                continue;
            }

            if (is_dir($path)) {
                $this->scanDirectory($path, $files, $bytes);
                continue;
            }

            if (is_file($path)) {
                ++$files;
                $size = @filesize($path);

                if ($size !== false) {
                    $bytes += $size;
                }
            }
        }
    }

    private function removePath(string $path, int &$deleted): void
    {
        if (is_link($path) || is_file($path)) {
            if (@unlink($path)) {
                ++$deleted;
            }

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = @scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removePath($path . '/' . $entry, $deleted);
            }
        }

        @rmdir($path);
    }

    private function resolveBackupDirectory(): string
    {
        $configured = trim($this->backupDirectory ?? $this->env('BACKUP_DIR', 'storage/backups'));

        if ($configured === '') {
            $configured = 'storage/backups';
        }

        $isAbsolute = str_starts_with($configured, '/')
            || str_starts_with($configured, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $configured) === 1;

        if ($isAbsolute) {
            return rtrim($configured, '/\\');
        }

        return rtrim($this->basePath, '/\\') . '/' . trim($configured, '/\\');
    }

    private function displayPath(string $absolutePath): string
    {
        $basePath = rtrim($this->basePath, '/\\');
        $path = rtrim($absolutePath, '/\\');

        if ($path === $basePath) {
            return '.';
        }

        if (str_starts_with($path, $basePath . '/')) {
            return substr($path, strlen($basePath) + 1);
        }

        return $path;
    }

    private function env(string $key, string $default): string
    {
        $value = getenv($key);

        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (isset($_ENV[$key]) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
            return $_ENV[$key];
        }

        if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }

        return $default;
    }

    private function formatDateTime(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '—';
        }

        try {
            return Carbon::parse($iso)->format('d.m.Y H:i:s');
        } catch (\Throwable) {
            return $iso;
        }
    }
}
