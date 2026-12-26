<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class SystemCheckCommandTest extends TestCase
{
    private string $tempDir;
    private string $databasePath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mvc-system-check-cli-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
        $this->databasePath = $this->tempDir . '/blog.sqlite';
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
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testRunWritesHistorySnapshotAndSuccessMarker(): void
    {
        $result = $this->runCommand(['--quiet']);

        self::assertSame(0, $result['exit']);
        self::assertSame('', $result['output']);

        $historyPath = $this->tempDir . '/history/history.jsonl';
        self::assertFileExists($historyPath);
        $lines = file($historyPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);

        $snapshot = json_decode((string) $lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        self::assertIsString($snapshot['recorded_at'] ?? null);
        self::assertGreaterThan(0, $snapshot['database_size_bytes'] ?? 0);
        self::assertSame(0, $snapshot['cron_errors']);
        self::assertSame([], $snapshot['cron_error_tasks']);
        foreach ([
            'disk_free_bytes',
            'disk_used_percent',
            'backup_age_days',
            'permission_problems',
            'missing_required_extensions',
        ] as $key) {
            self::assertArrayHasKey($key, $snapshot);
        }

        $markerRaw = (string) file_get_contents($this->tempDir . '/task-status/system-check.json');
        $marker = json_decode($markerRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('system-check', $marker['task']);
        self::assertSame('success', $marker['status']);
        self::assertStringContainsString('Снимок записан', $marker['message']);
    }

    public function testDryRunShowsSnapshotWithoutWritingHistoryOrMarker(): void
    {
        $result = $this->runCommand(['--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Пробный запуск системной проверки', $result['output']);
        self::assertStringContainsString('БД:', $result['output']);
        self::assertStringContainsString('Свободно на диске:', $result['output']);
        self::assertStringContainsString('Бэкап:', $result['output']);
        self::assertStringContainsString('Ошибок cron: 0', $result['output']);
        self::assertFileDoesNotExist($this->tempDir . '/history/history.jsonl');
        self::assertFileDoesNotExist($this->tempDir . '/task-status/system-check.json');
    }

    public function testHelpUnknownOptionsAndFailureWriteErrorMarkerAndLog(): void
    {
        $help = $this->runCommand(['--help']);
        self::assertSame(0, $help['exit']);
        self::assertStringContainsString('php bin/system-check.php', $help['output']);

        $unknown = $this->runCommand(['--unknown']);
        self::assertSame(1, $unknown['exit']);
        self::assertStringContainsString('Неизвестная опция', $unknown['output']);

        $failed = $this->runCommand([], ['DB_CONNECTION' => 'unsupported-driver']);
        self::assertSame(1, $failed['exit']);
        self::assertStringContainsString('Ошибка системной проверки', $failed['output']);
        self::assertFileDoesNotExist($this->tempDir . '/history/history.jsonl');

        $markerRaw = (string) file_get_contents($this->tempDir . '/task-status/system-check.json');
        $marker = json_decode($markerRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('system-check', $marker['task']);
        self::assertSame('error', $marker['status']);
        self::assertStringContainsString('Ошибка системной проверки', $marker['message']);

        $logFiles = glob($this->tempDir . '/logs/app-*.log') ?: [];
        self::assertNotEmpty($logFiles);
        self::assertStringContainsString('Ошибка системной проверки', (string) file_get_contents($logFiles[0]));
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $overrides
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $args, array $overrides = []): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/system-check.php'], $args);
        $environment = array_replace([
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->databasePath,
            'TASK_STATUS_DIR' => $this->tempDir . '/task-status',
            'SYSTEM_CHECK_HISTORY_DIR' => $this->tempDir . '/history',
            'BACKUP_DIR' => $this->tempDir . '/backups',
            'LOG_DIR' => $this->tempDir . '/logs',
            'PATH' => (string) getenv('PATH'),
        ], $overrides);
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            $environment,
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
