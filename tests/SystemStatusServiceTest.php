<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Logger;
use App\Repositories\SystemStatusRepository;
use App\Services\SystemStatusService;
use App\Services\TaskStatusService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class SystemStatusServiceTest extends TestCase
{
    private string $basePath;
    private Capsule $capsule;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-system-status-' . bin2hex(random_bytes(6));

        foreach ([
            'storage/cache/twig',
            'storage/cache/task-status',
            'storage/logs',
            'storage/media-meta',
            'storage/trash/media',
            'storage/backups',
            'public/images/posts/books',
            'public/uploads/editor/nested',
            'public/uploads/thumbs',
        ] as $directory) {
            mkdir($this->basePath . '/' . $directory, 0o775, true);
        }

        file_put_contents($this->basePath . '/storage/database.sqlite', str_repeat('x', 2048));
        file_put_contents($this->basePath . '/.env', "APP_ENV=testing\n");

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $this->basePath . '/storage/database.sqlite',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testOverviewCollectsEnvironmentDatabaseDiskMediaBackupsCronAndPermissions(): void
    {
        $taskStatus = new TaskStatusService($this->basePath);
        $startedAt = Carbon::parse('2026-12-21 03:15:00 UTC');
        $finishedAt = Carbon::parse('2026-12-21 03:15:05 UTC');
        $taskStatus->success(
            TaskStatusService::TASK_BACKUP,
            'Архив создан: таблиц 12, строк 345, файлов 6.',
            $startedAt,
            $finishedAt,
        );
        $taskStatus->failure(
            TaskStatusService::TASK_CLEANUP_MEDIA_TRASH,
            'Ошибка очистки корзины медиатеки: нет прав.',
            $startedAt,
            $finishedAt,
        );
        $taskStatus->success(
            TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS,
            'Удалено записей журнала действий: 2 (старше 90 дн.).',
            $startedAt,
            $finishedAt,
        );

        file_put_contents($this->basePath . '/public/images/posts/cover.jpg', str_repeat('a', 100));
        file_put_contents($this->basePath . '/public/images/posts/books/book.jpg', str_repeat('b', 50));
        file_put_contents($this->basePath . '/public/uploads/editor/nested/image.png', str_repeat('c', 200));
        file_put_contents($this->basePath . '/public/uploads/thumbs/preview.webp', str_repeat('d', 30));
        file_put_contents($this->basePath . '/storage/media-meta/meta.json', str_repeat('e', 20));
        file_put_contents($this->basePath . '/storage/trash/media/deleted.webp', str_repeat('f', 10));

        $oldBackup = $this->basePath . '/storage/backups/backup-20261219-031500.zip';
        $newBackup = $this->basePath . '/storage/backups/backup-20261220-031500.zip';
        file_put_contents($oldBackup, str_repeat('o', 100));
        file_put_contents($newBackup, str_repeat('n', 300));
        touch($oldBackup, 1_766_000_000);
        touch($newBackup, 1_766_100_000);

        $service = new SystemStatusService(
            $this->basePath,
            new SystemStatusRepository($this->capsule->getConnection()),
            $taskStatus,
            'storage/backups',
        );

        $overview = $service->overview();

        self::assertSame(0, $overview['permission_problems']);
        self::assertSame(PHP_VERSION, $overview['php']['version']);
        self::assertSame(PHP_SAPI, $overview['php']['sapi']);
        self::assertNotEmpty($overview['php']['extensions']);
        self::assertSame(0, $overview['php']['missing_required']);

        self::assertSame('sqlite', $overview['database']['driver']);
        self::assertSame('SQLite', $overview['database']['driver_label']);
        self::assertSame($this->basePath . '/storage/database.sqlite', $overview['database']['name']);
        self::assertSame(2048, $overview['database']['size_bytes']);
        self::assertSame('2 КБ', $overview['database']['size']);

        self::assertTrue($overview['disk']['available']);
        self::assertNotSame('н/д', $overview['disk']['free']);
        self::assertIsInt($overview['disk']['used_percent']);

        self::assertSame(2, $overview['media']['items'][0]['files']);
        self::assertSame(150, $overview['media']['items'][0]['bytes']);
        self::assertSame(1, $overview['media']['items'][1]['files']);
        self::assertSame(200, $overview['media']['items'][1]['bytes']);
        self::assertSame(1, $overview['media']['items'][2]['files']);
        self::assertSame(30, $overview['media']['items'][2]['bytes']);
        self::assertSame(1, $overview['media']['items'][3]['files']);
        self::assertSame(20, $overview['media']['items'][3]['bytes']);
        self::assertSame(1, $overview['media']['items'][4]['files']);
        self::assertSame(10, $overview['media']['items'][4]['bytes']);
        self::assertSame(6, $overview['media']['total_files']);
        self::assertSame(410, $overview['media']['total_bytes']);
        self::assertSame('410 Б', $overview['media']['total_size']);

        self::assertSame('storage/backups', $overview['backups']['directory']);
        self::assertTrue($overview['backups']['exists']);
        self::assertTrue($overview['backups']['writable']);
        self::assertSame(2, $overview['backups']['files']);
        self::assertSame(400, $overview['backups']['total_bytes']);
        self::assertSame('400 Б', $overview['backups']['total_size']);
        self::assertSame('backup-20261220-031500.zip', $overview['backups']['latest']['name']);
        self::assertSame('300 Б', $overview['backups']['latest']['size']);
        self::assertSame('backup-20261220-031500.zip', $overview['backups']['items'][0]['name']);
        self::assertSame('backup-20261219-031500.zip', $overview['backups']['items'][1]['name']);
        self::assertSame(0, $overview['backups']['more']);

        self::assertCount(4, $overview['tasks']);
        self::assertSame('success', $overview['tasks'][0]['status']);
        self::assertSame('Успешно', $overview['tasks'][0]['status_label']);
        self::assertSame('Архив создан: таблиц 12, строк 345, файлов 6.', $overview['tasks'][0]['message']);
        self::assertSame('21.12.2026 03:15:05', $overview['tasks'][0]['finished_at_formatted']);
        self::assertSame('error', $overview['tasks'][1]['status']);
        self::assertSame('Ошибка', $overview['tasks'][1]['status_label']);
        self::assertSame('danger', $overview['tasks'][1]['status_class']);
        self::assertSame('cleanup-admin-actions', $overview['tasks'][2]['key']);
        self::assertSame('success', $overview['tasks'][2]['status']);
        self::assertSame('Удалено записей журнала действий: 2 (старше 90 дн.).', $overview['tasks'][2]['message']);
        self::assertSame('system-check', $overview['tasks'][3]['key']);
        self::assertSame('never', $overview['tasks'][3]['status']);
        self::assertSame('php bin/system-check.php --quiet', $overview['tasks'][3]['command']);

        $permissions = [];

        foreach ($overview['permissions'] as $permission) {
            $permissions[$permission['path']] = $permission;
        }

        self::assertTrue($permissions['storage/cache/twig']['ok']);
        self::assertTrue($permissions['storage/backups']['ok']);
        self::assertTrue($permissions['.env']['ok']);
        self::assertSame('Доступен для записи', $permissions['public/images/posts']['status_label']);

        self::assertSame('storage/cache/twig', $overview['twig_cache']['path']);
        self::assertTrue($overview['twig_cache']['exists']);
        self::assertTrue($overview['twig_cache']['writable']);
        self::assertSame(0, $overview['twig_cache']['files']);
    }

    public function testMissingDirectoriesAndTaskMarkersAreReported(): void
    {
        rmdir($this->basePath . '/storage/logs');
        unlink($this->basePath . '/.env');

        $service = new SystemStatusService(
            $this->basePath,
            new SystemStatusRepository($this->capsule->getConnection()),
            new TaskStatusService($this->basePath),
            'storage/missing-backups',
        );
        $overview = $service->overview();

        self::assertSame(3, $overview['permission_problems']);

        $permissions = [];

        foreach ($overview['permissions'] as $permission) {
            $permissions[$permission['path']] = $permission;
        }

        self::assertFalse($permissions['storage/logs']['exists']);
        self::assertSame('Не найден', $permissions['storage/logs']['status_label']);
        self::assertFalse($permissions['.env']['exists']);
        self::assertFalse($overview['backups']['exists']);
        self::assertSame(0, $overview['backups']['files']);
        self::assertNull($overview['backups']['latest']);
        self::assertSame('never', $overview['tasks'][0]['status']);
        self::assertSame('Нет данных', $overview['tasks'][0]['status_label']);
        self::assertSame('secondary', $overview['tasks'][0]['status_class']);
        self::assertSame('—', $overview['tasks'][0]['finished_at_formatted']);
    }

    public function testClearTwigCacheRemovesFilesAndKeepsRootDirectory(): void
    {
        mkdir($this->basePath . '/storage/cache/twig/ab', 0o775, true);
        file_put_contents($this->basePath . '/storage/cache/twig/index.html.twig', 'cache-1');
        file_put_contents($this->basePath . '/storage/cache/twig/ab/nested.php', 'cache-2');
        file_put_contents($this->basePath . '/storage/cache/twig/ab/another.php', 'cache-3');

        $service = new SystemStatusService(
            $this->basePath,
            new SystemStatusRepository($this->capsule->getConnection()),
            new TaskStatusService($this->basePath),
            'storage/backups',
        );

        $before = $service->overview();
        self::assertSame(3, $before['twig_cache']['files']);
        self::assertSame(21, $before['twig_cache']['bytes']);

        self::assertSame(3, $service->clearTwigCache());
        self::assertDirectoryExists($this->basePath . '/storage/cache/twig');
        self::assertDirectoryDoesNotExist($this->basePath . '/storage/cache/twig/ab');
        self::assertSame([], array_values(array_diff(scandir($this->basePath . '/storage/cache/twig') ?: [], ['.', '..'])));

        $after = $service->overview();
        self::assertSame(0, $after['twig_cache']['files']);
        self::assertSame(0, $after['twig_cache']['bytes']);
        self::assertSame(0, $service->clearTwigCache());
    }

    public function testOverviewIncludesRecentErrorLogEntries(): void
    {
        $logFile = $this->basePath . '/storage/logs/app-2026-12-21.log';
        file_put_contents(
            $logFile,
            json_encode([
                'timestamp' => '2026-12-21T10:15:00+00:00',
                'level' => 'info',
                'message' => 'Информация',
                'context' => [],
            ], JSON_THROW_ON_ERROR) . "\n"
            . json_encode([
                'timestamp' => '2026-12-21T10:16:00+00:00',
                'level' => 'error',
                'message' => 'Сбой задачи: таймаут',
                'context' => [
                    'exception' => 'RuntimeException',
                    'file' => $this->basePath . '/src/Service.php',
                    'line' => 42,
                    'trace' => '#0 ' . $this->basePath . '/src/Service.php:42 Demo::run()',
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $service = new SystemStatusService(
            $this->basePath,
            new SystemStatusRepository($this->capsule->getConnection()),
            new TaskStatusService($this->basePath),
            'storage/backups',
            new Logger($this->basePath, null, 7),
        );
        $logs = $service->overview()['logs'];

        self::assertSame('storage/logs', $logs['directory']);
        self::assertSame(7, $logs['retention_days']);
        self::assertSame(1, $logs['files']);
        self::assertSame('Ошибка', $logs['errors'][0]['level_label']);
        self::assertSame('Сбой задачи: таймаут', $logs['errors'][0]['message']);
        self::assertSame('RuntimeException', $logs['errors'][0]['exception']);
        self::assertSame('src/Service.php', $logs['errors'][0]['file']);
        self::assertSame('#0 src/Service.php:42 Demo::run()', $logs['errors'][0]['trace']);
        self::assertSame(42, $logs['errors'][0]['line']);
        self::assertSame('21.12.2026 10:16:00', $logs['errors'][0]['timestamp_formatted']);
        self::assertCount(1, $logs['errors']);
    }

    public function testFormatsBytes(): void
    {
        $service = new SystemStatusService(
            $this->basePath,
            new SystemStatusRepository($this->capsule->getConnection()),
            new TaskStatusService($this->basePath),
            'storage/backups',
        );

        self::assertSame('0 Б', $service->formatBytes(0));
        self::assertSame('512 Б', $service->formatBytes(512));
        self::assertSame('1 КБ', $service->formatBytes(1024));
        self::assertSame('1,5 КБ', $service->formatBytes(1536));
        self::assertSame('2 МБ', $service->formatBytes(2 * 1024 * 1024));
        self::assertSame('1,3 ГБ', $service->formatBytes((int) (1.25 * 1024 * 1024 * 1024)));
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
