<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\AdminAction;
use App\Repositories\AdminActionRepository;
use App\Services\AdminActionCleanupTask;
use App\Services\TaskStatusService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AdminActionCleanupTaskTest extends TestCase
{
    private string $basePath;
    private Capsule $capsule;
    private AdminActionRepository $repository;
    private TaskStatusService $taskStatus;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mvc-admin-action-cleanup-' . bin2hex(random_bytes(6));
        mkdir($this->basePath, 0o775, true);

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        Schema::create($this->capsule, true);
        $this->repository = new AdminActionRepository();
        $this->taskStatus = new TaskStatusService($this->basePath);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->basePath);
    }

    public function testDryRunReportsOldEntriesWithoutDeletingOrWritingMarker(): void
    {
        $now = Carbon::parse('2026-12-24 12:00:00 UTC');
        $this->makeAction('Старая', $now->copy()->subDays(91));
        $this->makeAction('Граница', $now->copy()->subDays(90));
        $this->makeAction('Свежая', $now->copy()->subDays(10));

        $task = new AdminActionCleanupTask($this->repository, $this->taskStatus);

        self::assertSame(1, $task->run(90, true, $now));
        self::assertSame(3, AdminAction::query()->count());
        self::assertNull($this->taskStatus->get(TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS));
    }

    public function testRunDeletesOnlyOldEntriesAndWritesSuccessMarkers(): void
    {
        $now = Carbon::parse('2026-12-24 12:00:00 UTC');
        $this->makeAction('Старая', $now->copy()->subDays(91));
        $this->makeAction('Граница', $now->copy()->subDays(90));
        $this->makeAction('Свежая', $now->copy()->subDays(10));

        $task = new AdminActionCleanupTask($this->repository, $this->taskStatus);

        self::assertSame(1, $task->run(90, false, $now));
        self::assertSame(['Граница', 'Свежая'], AdminAction::query()->orderBy('id')->pluck('label')->all());

        $marker = $this->taskStatus->get(TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS);
        self::assertNotNull($marker);
        self::assertSame('success', $marker['status']);
        self::assertSame('Удалено записей журнала действий: 1 (старше 90 дн.).', $marker['message']);
        self::assertNotSame('', $marker['started_at']);
        self::assertNotSame('', $marker['finished_at']);

        self::assertSame(0, $task->run(90, false, $now));
        $emptyMarker = $this->taskStatus->get(TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS);
        self::assertNotNull($emptyMarker);
        self::assertSame('success', $emptyMarker['status']);
        self::assertSame('Записей журнала действий для удаления нет.', $emptyMarker['message']);
    }

    public function testRunRejectsInvalidRetentionDays(): void
    {
        $task = new AdminActionCleanupTask($this->repository, $this->taskStatus);

        $this->expectException(InvalidArgumentException::class);
        $task->run(0);
    }

    public function testFailureWritesErrorMarkerAndRethrows(): void
    {
        $this->capsule->getConnection()->getSchemaBuilder()->drop('admin_actions');
        $task = new AdminActionCleanupTask($this->repository, $this->taskStatus);

        try {
            $task->run(90, false, Carbon::parse('2026-12-24 12:00:00 UTC'));
            self::fail('Ожидалось исключение при недоступной таблице.');
        } catch (\Throwable) {
        }

        $marker = $this->taskStatus->get(TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS);
        self::assertNotNull($marker);
        self::assertSame('error', $marker['status']);
        self::assertStringContainsString('Ошибка очистки журнала действий:', $marker['message']);
    }

    private function makeAction(string $label, Carbon $createdAt): AdminAction
    {
        $action = new AdminAction();
        $action->user_id = null;
        $action->user_name = 'Редактор';
        $action->user_email = 'editor@example.com';
        $action->action = 'article.update';
        $action->entity_type = 'article';
        $action->entity_id = 1;
        $action->label = $label;
        $action->ip_address = '203.0.113.9';
        $action->created_at = $createdAt;
        $action->updated_at = $createdAt;
        $this->repository->save($action);

        return $action;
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
