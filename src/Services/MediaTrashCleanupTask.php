<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Выполняет очистку корзины медиатеки и записывает маркер cron-задачи.
 */
final class MediaTrashCleanupTask
{
    public function __construct(
        private readonly string $basePath,
        private readonly TaskStatusService $taskStatusService,
        private readonly ?Logger $logger = null,
    ) {}

    /**
     * @return list<string> ID удалённых или просроченных записей корзины.
     */
    public function run(bool $dryRun = false, ?Carbon $startedAt = null): array
    {
        $startedAt ??= Carbon::now();

        try {
            $service = new MediaTrashService($this->basePath, new MediaThumbnailService($this->basePath));
            $expired = $service->purgeExpired($dryRun);
        } catch (Throwable $exception) {
            $this->logger?->exception($exception, 'Ошибка очистки корзины медиатеки');

            if (!$dryRun) {
                $this->taskStatusService->failure(
                    TaskStatusService::TASK_CLEANUP_MEDIA_TRASH,
                    'Ошибка очистки корзины медиатеки: ' . $exception->getMessage(),
                    $startedAt,
                );
            }

            throw $exception;
        }

        if ($dryRun) {
            return $expired;
        }

        $count = count($expired);

        $this->taskStatusService->success(
            TaskStatusService::TASK_CLEANUP_MEDIA_TRASH,
            $count === 0
                ? 'Просроченных файлов в корзине нет.'
                : sprintf('Удалено из корзины файлов: %d.', $count),
            $startedAt,
        );

        return $expired;
    }
}
