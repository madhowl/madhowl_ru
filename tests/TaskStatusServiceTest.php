<?php

declare(strict_types=1);

namespace Tests;

use App\Services\TaskStatusService;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TaskStatusServiceTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-task-status-' . bin2hex(random_bytes(6));
        mkdir($this->basePath, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testWritesAndReadsSuccessAndFailureMarkers(): void
    {
        $service = new TaskStatusService($this->basePath);
        $startedAt = Carbon::parse('2026-12-21 10:00:00 UTC');
        $finishedAt = Carbon::parse('2026-12-21 10:00:02 UTC');

        self::assertTrue($service->success(
            TaskStatusService::TASK_BACKUP,
            'Архив создан: таблиц 12, строк 345, файлов 6.',
            $startedAt,
            $finishedAt,
        ));

        $markerPath = $this->basePath . '/storage/cache/task-status/backup.json';
        self::assertFileExists($markerPath);
        $decoded = json_decode((string) file_get_contents($markerPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('backup', $decoded['task']);
        self::assertSame('success', $decoded['status']);
        self::assertStringNotContainsString('password', (string) file_get_contents($markerPath));
        self::assertSame([], glob($this->basePath . '/storage/cache/task-status/.*.tmp') ?: []);

        $stored = $service->get(TaskStatusService::TASK_BACKUP);

        self::assertNotNull($stored);
        self::assertSame('success', $stored['status']);
        self::assertSame('Архив создан: таблиц 12, строк 345, файлов 6.', $stored['message']);
        self::assertSame($startedAt->toIso8601String(), $stored['started_at']);
        self::assertSame($finishedAt->toIso8601String(), $stored['finished_at']);

        self::assertTrue($service->failure(
            TaskStatusService::TASK_CLEANUP_MEDIA_TRASH,
            'Не удалось удалить файл.',
            $startedAt,
            $finishedAt,
        ));

        $failed = $service->get(TaskStatusService::TASK_CLEANUP_MEDIA_TRASH);

        self::assertNotNull($failed);
        self::assertSame('error', $failed['status']);
        self::assertSame('Не удалось удалить файл.', $failed['message']);
    }

    public function testMissingOrCorruptMarkerReturnsNull(): void
    {
        $service = new TaskStatusService($this->basePath);

        self::assertNull($service->get(TaskStatusService::TASK_BACKUP));

        mkdir($this->basePath . '/storage/cache/task-status', 0o775, true);
        file_put_contents($this->basePath . '/storage/cache/task-status/backup.json', '{broken');
        file_put_contents(
            $this->basePath . '/storage/cache/task-status/cleanup-media-trash.json',
            json_encode([
                'task' => 'wrong-task',
                'status' => 'success',
                'message' => '',
                'started_at' => '2026-12-21T10:00:00+00:00',
                'finished_at' => '2026-12-21T10:00:00+00:00',
            ], JSON_THROW_ON_ERROR),
        );

        self::assertNull($service->get(TaskStatusService::TASK_BACKUP));
        self::assertNull($service->get(TaskStatusService::TASK_CLEANUP_MEDIA_TRASH));
    }

    public function testRejectsInvalidTaskOrStatus(): void
    {
        $service = new TaskStatusService($this->basePath);

        try {
            $service->record('../escape', TaskStatusService::STATUS_SUCCESS);
            self::fail('Ожидалось исключение для недопустимого имени задачи.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        $service->record(TaskStatusService::TASK_BACKUP, 'unknown');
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
