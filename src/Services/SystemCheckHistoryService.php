<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * История системных проверок в JSONL-файле storage/cache/system-checks/history.jsonl.
 *
 * Запись атомарная (FILE_APPEND | LOCK_EX), чтение пропускает повреждённые строки.
 * Старые снимки удаляются по сроку хранения и лимиту количества записей.
 */
final class SystemCheckHistoryService
{
    public const int DEFAULT_RETENTION_DAYS = 90;
    public const int DEFAULT_MAX_RECORDS = 500;
    private const string DEFAULT_DIRECTORY = 'storage/cache/system-checks';
    private const int MAX_RETENTION_DAYS = 3650;
    private const int MAX_RECORDS = 10000;

    private readonly string $directory;
    private readonly int $retentionDays;
    private readonly int $maxRecords;

    public function __construct(
        string $basePath,
        ?string $directory = null,
        int $retentionDays = self::DEFAULT_RETENTION_DAYS,
        int $maxRecords = self::DEFAULT_MAX_RECORDS,
    ) {
        $path = $directory !== null && trim($directory) !== ''
            ? trim($directory)
            : self::DEFAULT_DIRECTORY;
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

        $this->directory = $isAbsolute
            ? rtrim($path, '/\\')
            : rtrim($basePath, '/\\') . '/' . trim($path, '/\\');
        $this->retentionDays = max(1, min(self::MAX_RETENTION_DAYS, $retentionDays));
        $this->maxRecords = max(1, min(self::MAX_RECORDS, $maxRecords));
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function historyPath(): string
    {
        return $this->directory . '/history.jsonl';
    }

    /**
     * Создаёт нормализованный снимок из результата SystemStatusService::overview().
     *
     * @param array<string, mixed> $overview
     * @return array{
     *     recorded_at: string,
     *     database_size_bytes: int|null,
     *     disk_free_bytes: int|null,
     *     disk_used_percent: int|null,
     *     backup_age_days: int|null,
     *     cron_errors: int,
     *     cron_error_tasks: list<string>,
     *     permission_problems: int,
     *     missing_required_extensions: int
     * }
     */
    public function buildSnapshot(array $overview, ?Carbon $at = null): array
    {
        $at ??= Carbon::now();
        $database = is_array($overview['database'] ?? null) ? $overview['database'] : [];
        $disk = is_array($overview['disk'] ?? null) ? $overview['disk'] : [];
        $php = is_array($overview['php'] ?? null) ? $overview['php'] : [];
        $backups = is_array($overview['backups'] ?? null) ? $overview['backups'] : [];
        $latestBackup = is_array($backups['latest'] ?? null) ? $backups['latest'] : null;
        $tasks = is_array($overview['tasks'] ?? null) ? $overview['tasks'] : [];
        $errorTasks = [];

        foreach ($tasks as $task) {
            if (!is_array($task) || ($task['status'] ?? null) !== TaskStatusService::STATUS_ERROR) {
                continue;
            }

            $key = is_string($task['key'] ?? null) ? trim($task['key']) : '';

            if ($key !== '') {
                $errorTasks[] = $key;
            }
        }

        $backupAgeDays = null;

        if ($latestBackup !== null && is_string($latestBackup['modified_at_iso'] ?? null)) {
            try {
                $modifiedAt = Carbon::parse($latestBackup['modified_at_iso']);
                $backupAgeDays = intdiv(max(0, $at->getTimestamp() - $modifiedAt->getTimestamp()), 86400);
            } catch (\Throwable) {
                $backupAgeDays = null;
            }
        }

        return [
            'recorded_at' => $at->toIso8601String(),
            'database_size_bytes' => $this->nullableInt($database['size_bytes'] ?? null),
            'disk_free_bytes' => $this->nullableInt($disk['free_bytes'] ?? null),
            'disk_used_percent' => $this->nullablePercent($disk['used_percent'] ?? null),
            'backup_age_days' => $backupAgeDays,
            'cron_errors' => count($errorTasks),
            'cron_error_tasks' => array_values(array_unique($errorTasks)),
            'permission_problems' => max(0, $this->nullableInt($overview['permission_problems'] ?? null) ?? 0),
            'missing_required_extensions' => max(0, $this->nullableInt($php['missing_required'] ?? null) ?? 0),
        ];
    }

    /**
     * Строит снимок по overview и дозаписывает его в историю.
     *
     * @param array<string, mixed> $overview
     */
    public function recordOverview(array $overview, ?Carbon $at = null): bool
    {
        $snapshot = $this->buildSnapshot($overview, $at);

        return $this->append($snapshot, $at);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function append(array $snapshot, ?Carbon $now = null): bool
    {
        $normalized = $this->normalizeSnapshot($snapshot);

        if ($normalized === null) {
            return false;
        }

        try {
            $encoded = json_encode(
                $normalized,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException) {
            return false;
        }

        if (is_link($this->directory)) {
            return false;
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            return false;
        }

        $path = $this->historyPath();

        if (is_link($path)) {
            return false;
        }

        $written = @file_put_contents($path, $encoded . "\n", FILE_APPEND | LOCK_EX);

        if ($written === false) {
            return false;
        }

        $this->prune($now);

        return true;
    }

    /**
     * Возвращает последние снимки в хронологическом порядке.
     *
     * @return list<array{
     *     recorded_at: string,
     *     database_size_bytes: int|null,
     *     disk_free_bytes: int|null,
     *     disk_used_percent: int|null,
     *     backup_age_days: int|null,
     *     cron_errors: int,
     *     cron_error_tasks: list<string>,
     *     permission_problems: int,
     *     missing_required_extensions: int
     * }>
     */
    public function history(?int $limit = null): array
    {
        if ($limit !== null && $limit < 1) {
            return [];
        }

        $path = $this->historyPath();

        if (!is_file($path) || is_link($path)) {
            return [];
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return [];
        }

        $records = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                continue;
            }

            try {
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                continue;
            }

            $normalized = $this->normalizeSnapshot($decoded);

            if ($normalized !== null) {
                $records[] = $normalized;
            }
        }

        if ($limit !== null && count($records) > $limit) {
            $records = array_slice($records, -$limit);
        }

        return $records;
    }

    /**
     * @return array{
     *     has_history: bool,
     *     records: list<array<string, mixed>>,
     *     current: array<string, mixed>|null,
     *     previous: array<string, mixed>|null
     * }
     */
    public function dynamics(int $limit = 10): array
    {
        $records = $this->history($limit);
        $count = count($records);
        $current = $count > 0 ? $records[$count - 1] : null;
        $previous = $count > 1 ? $records[$count - 2] : null;

        return [
            'has_history' => $current !== null,
            'records' => $records,
            'current' => $current,
            'previous' => $previous,
        ];
    }

    public function prune(?Carbon $now = null): void
    {
        $path = $this->historyPath();

        if (!is_file($path) || is_link($path)) {
            return;
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return;
        }

        $now ??= Carbon::now();
        $cutoff = $now->getTimestamp() - $this->retentionDays * 86400;
        $records = [];
        $invalid = 0;

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                continue;
            }

            try {
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                ++$invalid;
                continue;
            }

            $normalized = $this->normalizeSnapshot($decoded);

            if ($normalized === null) {
                ++$invalid;
                continue;
            }

            try {
                $timestamp = Carbon::parse($normalized['recorded_at'])->getTimestamp();
            } catch (\Throwable) {
                ++$invalid;
                continue;
            }

            if ($timestamp >= $cutoff) {
                $records[] = $normalized;
            }
        }

        if (count($records) > $this->maxRecords) {
            $records = array_slice($records, -$this->maxRecords);
        }

        if ($invalid === 0 && count($records) === count($lines)) {
            return;
        }

        if ($records === []) {
            @unlink($path);

            return;
        }

        $contents = '';

        foreach ($records as $record) {
            try {
                $contents .= json_encode(
                    $record,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ) . "\n";
            } catch (\JsonException) {
                continue;
            }
        }

        $tempPath = $this->directory . '/.history-' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tempPath, $contents, LOCK_EX) === false) {
            return;
        }

        if (!@rename($tempPath, $path)) {
            @unlink($tempPath);
        }
    }

    /**
     * @return array{
     *     recorded_at: string,
     *     database_size_bytes: int|null,
     *     disk_free_bytes: int|null,
     *     disk_used_percent: int|null,
     *     backup_age_days: int|null,
     *     cron_errors: int,
     *     cron_error_tasks: list<string>,
     *     permission_problems: int,
     *     missing_required_extensions: int
     * }|null
     */
    private function normalizeSnapshot(mixed $data): ?array
    {
        if (!is_array($data) || !is_string($data['recorded_at'] ?? null) || trim($data['recorded_at']) === '') {
            return null;
        }

        try {
            $recordedAt = Carbon::parse($data['recorded_at']);
        } catch (\Throwable) {
            return null;
        }

        $cronErrorTasks = [];

        if (is_array($data['cron_error_tasks'] ?? null)) {
            foreach ($data['cron_error_tasks'] as $task) {
                if (is_string($task) && trim($task) !== '') {
                    $cronErrorTasks[] = trim($task);
                }
            }
        }

        return [
            'recorded_at' => $recordedAt->toIso8601String(),
            'database_size_bytes' => $this->nullableInt($data['database_size_bytes'] ?? null),
            'disk_free_bytes' => $this->nullableInt($data['disk_free_bytes'] ?? null),
            'disk_used_percent' => $this->nullablePercent($data['disk_used_percent'] ?? null),
            'backup_age_days' => $this->nullableInt($data['backup_age_days'] ?? null),
            'cron_errors' => max(0, $this->nullableInt($data['cron_errors'] ?? null) ?? 0),
            'cron_error_tasks' => array_values(array_unique($cronErrorTasks)),
            'permission_problems' => max(0, $this->nullableInt($data['permission_problems'] ?? null) ?? 0),
            'missing_required_extensions' => max(0, $this->nullableInt($data['missing_required_extensions'] ?? null) ?? 0),
        ];
    }

    private function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private function nullablePercent(mixed $value): ?int
    {
        $int = $this->nullableInt($value);

        return $int !== null && $int <= 100 ? $int : null;
    }
}
