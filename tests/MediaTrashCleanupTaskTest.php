<?php

declare(strict_types=1);

namespace Tests;

use App\Services\MediaTrashCleanupTask;
use App\Services\TaskStatusService;
use PHPUnit\Framework\TestCase;

final class MediaTrashCleanupTaskTest extends TestCase
{
    private string $basePath;
    private string $expiredId;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-trash-task-' . bin2hex(random_bytes(6));
        $this->expiredId = str_repeat('a', 32);
        $directory = $this->basePath . '/storage/trash/media/' . $this->expiredId;
        mkdir($directory, 0o775, true);
        file_put_contents($directory . '/original.png', 'image');
        file_put_contents($directory . '/meta.json', json_encode([
            'id' => $this->expiredId,
            'scope' => 'editor',
            'path' => 'uploads/editor/old.png',
            'name' => 'old.png',
            'size' => 5,
            'width' => 40,
            'height' => 30,
            'modified_at' => '2026-01-01T00:00:00+00:00',
            'deleted_at' => 1_000_000,
            'expires_at' => 1_000_000 + 7 * 24 * 60 * 60,
            'stored' => 'original.png',
            'alt' => '',
            'caption' => '',
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testDryRunReportsExpiredWithoutDeletingOrWritingMarker(): void
    {
        $taskStatus = new TaskStatusService($this->basePath);
        $task = new MediaTrashCleanupTask($this->basePath, $taskStatus);

        $expired = $task->run(true);

        self::assertSame([$this->expiredId], $expired);
        self::assertDirectoryExists($this->basePath . '/storage/trash/media/' . $this->expiredId);
        self::assertNull($taskStatus->get(TaskStatusService::TASK_CLEANUP_MEDIA_TRASH));
    }

    public function testRunDeletesExpiredAndWritesSuccessMarkers(): void
    {
        $taskStatus = new TaskStatusService($this->basePath);
        $task = new MediaTrashCleanupTask($this->basePath, $taskStatus);

        $expired = $task->run(false);

        self::assertSame([$this->expiredId], $expired);
        self::assertDirectoryDoesNotExist($this->basePath . '/storage/trash/media/' . $this->expiredId);

        $marker = $taskStatus->get(TaskStatusService::TASK_CLEANUP_MEDIA_TRASH);
        self::assertNotNull($marker);
        self::assertSame('success', $marker['status']);
        self::assertSame('Удалено из корзины файлов: 1.', $marker['message']);
        self::assertNotSame('', $marker['started_at']);
        self::assertNotSame('', $marker['finished_at']);

        self::assertSame([], $task->run(false));
        $emptyMarker = $taskStatus->get(TaskStatusService::TASK_CLEANUP_MEDIA_TRASH);
        self::assertNotNull($emptyMarker);
        self::assertSame('success', $emptyMarker['status']);
        self::assertSame('Просроченных файлов в корзине нет.', $emptyMarker['message']);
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
