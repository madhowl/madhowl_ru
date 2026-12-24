<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Repositories\AdminActionRepository;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * Удаляет старые записи журнала действий и записывает маркер cron-задачи.
 */
final class AdminActionCleanupTask
{
    public const int DEFAULT_RETENTION_DAYS = 90;

    public function __construct(
        private readonly AdminActionRepository $repository,
        private readonly TaskStatusService $taskStatusService,
        private readonly ?Logger $logger = null,
    ) {}

    public function run(
        int $days = self::DEFAULT_RETENTION_DAYS,
        bool $dryRun = false,
        ?Carbon $startedAt = null,
    ): int {
        if ($days < 1) {
            throw new InvalidArgumentException('Срок хранения должен быть положительным числом дней.');
        }

        $startedAt ??= Carbon::now();
        $cutoff = $startedAt->copy()->subDays($days);

        try {
            $count = $dryRun
                ? $this->repository->countOlderThan($cutoff)
                : $this->repository->deleteOlderThan($cutoff);
        } catch (Throwable $exception) {
            $this->logger?->exception($exception, 'Ошибка очистки журнала действий');

            if (!$dryRun) {
                $this->taskStatusService->failure(
                    TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS,
                    'Ошибка очистки журнала действий: ' . $exception->getMessage(),
                    $startedAt,
                );
            }

            throw $exception;
        }

        if ($dryRun) {
            return $count;
        }

        $this->taskStatusService->success(
            TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS,
            $count === 0
                ? 'Записей журнала действий для удаления нет.'
                : sprintf('Удалено записей журнала действий: %d (старше %d дн.).', $count, $days),
            $startedAt,
        );

        return $count;
    }
}
