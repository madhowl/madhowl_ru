<?php

declare(strict_types=1);

namespace Tests;

use App\Services\SystemCheckHistoryService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class SystemCheckHistoryServiceTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-system-history-' . bin2hex(random_bytes(6));
        mkdir($this->basePath, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testRecordOverviewBuildsSnapshotAndAppendsHistory(): void
    {
        $service = new SystemCheckHistoryService($this->basePath);
        $at = Carbon::parse('2026-12-27 12:00:00 UTC');
        $overview = $this->overview($at->copy()->subDays(3));
        $overview['database']['size_bytes'] = 2048;
        $overview['disk']['free_bytes'] = 4_200_000;
        $overview['disk']['used_percent'] = 42;
        $overview['tasks'][0]['status'] = 'error';
        $overview['tasks'][1]['status'] = 'never';
        $overview['permission_problems'] = 2;
        $overview['php']['missing_required'] = 1;

        self::assertTrue($service->recordOverview($overview, $at));
        self::assertFileExists($service->historyPath());

        $history = $service->history();
        self::assertCount(1, $history);
        self::assertSame([
            'recorded_at' => '2026-12-27T12:00:00+00:00',
            'database_size_bytes' => 2048,
            'disk_free_bytes' => 4_200_000,
            'disk_used_percent' => 42,
            'backup_age_days' => 3,
            'cron_errors' => 1,
            'cron_error_tasks' => ['backup'],
            'permission_problems' => 2,
            'missing_required_extensions' => 1,
        ], $history[0]);
    }

    public function testHistorySkipsCorruptedLinesAndDynamicsReturnsCurrentAndPrevious(): void
    {
        $service = new SystemCheckHistoryService($this->basePath);
        $path = $service->historyPath();
        mkdir(dirname($path), 0o775, true);

        $first = $this->snapshot('2026-12-26T12:00:00+00:00', ['database_size_bytes' => 1024]);
        $second = $this->snapshot('2026-12-27T12:00:00+00:00', ['database_size_bytes' => 2048]);
        file_put_contents(
            $path,
            json_encode($first, JSON_THROW_ON_ERROR) . "\n"
            . "{broken json\n"
            . json_encode(['recorded_at' => 'not-a-date'], JSON_THROW_ON_ERROR) . "\n"
            . "\n"
            . json_encode($second, JSON_THROW_ON_ERROR) . "\n",
        );

        $history = $service->history();
        self::assertCount(2, $history);
        self::assertSame(1024, $history[0]['database_size_bytes']);
        self::assertSame(2048, $history[1]['database_size_bytes']);
        self::assertCount(1, $service->history(1));
        self::assertSame([], $service->history(0));

        $dynamics = $service->dynamics();
        self::assertTrue($dynamics['has_history']);
        self::assertSame(2048, $dynamics['current']['database_size_bytes'] ?? null);
        self::assertSame(1024, $dynamics['previous']['database_size_bytes'] ?? null);
        self::assertCount(2, $dynamics['records']);

        $service->prune(Carbon::parse('2026-12-27 12:00:00 UTC'));
        $lines = array_values(array_filter(
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
            static fn(string $line): bool => trim($line) !== '',
        ));
        self::assertCount(2, $lines);

        foreach ($lines as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
        }
    }

    public function testPruneEnforcesMaxRecordsAndRetention(): void
    {
        $now = Carbon::parse('2026-12-27 12:00:00 UTC');
        $service = new SystemCheckHistoryService($this->basePath, null, 90, 2);

        self::assertTrue($service->append($this->snapshot($now->copy()->subHours(3)->toIso8601String()), $now));
        self::assertTrue($service->append($this->snapshot($now->copy()->subHours(2)->toIso8601String()), $now));
        self::assertTrue($service->append($this->snapshot($now->copy()->subHour()->toIso8601String()), $now));

        $history = $service->history();
        self::assertCount(2, $history);
        self::assertSame($now->copy()->subHours(2)->toIso8601String(), $history[0]['recorded_at']);
        self::assertSame($now->copy()->subHour()->toIso8601String(), $history[1]['recorded_at']);

        $shortRetention = new SystemCheckHistoryService($this->basePath, 'storage/short', 30, 500);
        self::assertTrue($shortRetention->append(
            $this->snapshot($now->copy()->subDays(31)->toIso8601String()),
            $now,
        ));
        self::assertSame([], $shortRetention->history());
        self::assertFileDoesNotExist($shortRetention->historyPath());
    }

    public function testInvalidSnapshotIsNotWritten(): void
    {
        $service = new SystemCheckHistoryService($this->basePath);

        self::assertFalse($service->append([]));
        self::assertFalse($service->append(['recorded_at' => 'not-a-date']));
        self::assertFileDoesNotExist($service->historyPath());
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(Carbon $latestBackupAt): array
    {
        return [
            'database' => ['size_bytes' => 1024],
            'disk' => ['free_bytes' => 8_000_000, 'used_percent' => 40],
            'php' => ['missing_required' => 0],
            'backups' => [
                'latest' => ['modified_at_iso' => $latestBackupAt->toIso8601String()],
            ],
            'tasks' => [
                ['key' => 'backup', 'status' => 'success', 'message' => ''],
                ['key' => 'cleanup-media-trash', 'status' => 'success', 'message' => ''],
            ],
            'permission_problems' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function snapshot(string $recordedAt, array $overrides = []): array
    {
        return array_replace([
            'recorded_at' => $recordedAt,
            'database_size_bytes' => 1024,
            'disk_free_bytes' => 8_000_000,
            'disk_used_percent' => 40,
            'backup_age_days' => 1,
            'cron_errors' => 0,
            'cron_error_tasks' => [],
            'permission_problems' => 0,
            'missing_required_extensions' => 0,
        ], $overrides);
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
