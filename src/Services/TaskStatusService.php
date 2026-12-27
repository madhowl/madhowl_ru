<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Хранит файлы-маркеры последнего выполнения CLI-задач cron.
 *
 * Маркеры лежат в storage/cache/task-status/{task}.json и содержат только
 * статус, время запуска/окончания и краткое сообщение без секретов.
 */
final class TaskStatusService
{
    public const string TASK_BACKUP = 'backup';
    public const string TASK_CLEANUP_MEDIA_TRASH = 'cleanup-media-trash';
    public const string TASK_CLEANUP_ADMIN_ACTIONS = 'cleanup-admin-actions';
    public const string TASK_SYSTEM_CHECK = 'system-check';

    public const string STATUS_SUCCESS = 'success';
    public const string STATUS_ERROR = 'error';

    private const string DEFAULT_DIRECTORY = 'storage/cache/task-status';
    private const string TASK_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';
    private const int MAX_MESSAGE_LENGTH = 500;

    private readonly string $directory;

    public function __construct(string $basePath, ?string $directory = null)
    {
        $path = $directory ?? self::DEFAULT_DIRECTORY;
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

        $this->directory = $isAbsolute
            ? rtrim($path, '/\\')
            : rtrim($basePath, '/\\') . '/' . trim($path, '/\\');
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function success(
        string $task,
        string $message = '',
        ?Carbon $startedAt = null,
        ?Carbon $finishedAt = null,
    ): bool {
        return $this->record($task, self::STATUS_SUCCESS, $message, $startedAt, $finishedAt);
    }

    public function failure(
        string $task,
        string $message = '',
        ?Carbon $startedAt = null,
        ?Carbon $finishedAt = null,
    ): bool {
        return $this->record($task, self::STATUS_ERROR, $message, $startedAt, $finishedAt);
    }

    public function record(
        string $task,
        string $status,
        string $message = '',
        ?Carbon $startedAt = null,
        ?Carbon $finishedAt = null,
    ): bool {
        if (preg_match(self::TASK_PATTERN, $task) !== 1) {
            throw new InvalidArgumentException('Некорректное имя задачи: ' . $task);
        }

        if (!in_array($status, [self::STATUS_SUCCESS, self::STATUS_ERROR], true)) {
            throw new InvalidArgumentException('Некорректный статус задачи: ' . $status);
        }

        $startedAt ??= Carbon::now();
        $finishedAt ??= Carbon::now();
        $payload = [
            'task' => $task,
            'status' => $status,
            'message' => mb_substr(trim($message), 0, self::MAX_MESSAGE_LENGTH),
            'started_at' => $startedAt->toIso8601String(),
            'finished_at' => $finishedAt->toIso8601String(),
        ];

        try {
            $encoded = json_encode(
                $payload,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . "\n";
        } catch (\JsonException) {
            return false;
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return false;
        }

        $path = $this->pathFor($task);
        $tempPath = $this->directory . '/.' . $task . '-' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tempPath, $encoded, LOCK_EX) === false) {
            return false;
        }

        if (!@rename($tempPath, $path)) {
            @unlink($tempPath);

            return false;
        }

        return true;
    }

    /**
     * @return array{
     *     task: string,
     *     status: string,
     *     message: string,
     *     started_at: string,
     *     finished_at: string
     * }|null
     */
    public function get(string $task): ?array
    {
        if (preg_match(self::TASK_PATTERN, $task) !== 1) {
            return null;
        }

        $path = $this->pathFor($task);

        if (!is_file($path) || is_link($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($data) || ($data['task'] ?? null) !== $task) {
            return null;
        }

        $status = $data['status'] ?? null;
        $message = $data['message'] ?? '';
        $startedAt = $data['started_at'] ?? null;
        $finishedAt = $data['finished_at'] ?? null;

        if (
            !in_array($status, [self::STATUS_SUCCESS, self::STATUS_ERROR], true)
            || !is_string($message)
            || !is_string($startedAt)
            || !is_string($finishedAt)
        ) {
            return null;
        }

        try {
            $started = Carbon::parse($startedAt);
            $finished = Carbon::parse($finishedAt);
        } catch (\Throwable) {
            return null;
        }

        return [
            'task' => $task,
            'status' => $status,
            'message' => $message,
            'started_at' => $started->toIso8601String(),
            'finished_at' => $finished->toIso8601String(),
        ];
    }

    private function pathFor(string $task): string
    {
        return $this->directory . '/' . $task . '.json';
    }
}
