<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Оценивает системную сводку по порогам из SettingsService/config/site.php
 * и формирует уведомления администратору о критичных и предупреждающих проблемах.
 */
final class SystemHealthService
{
    public const string LEVEL_CRITICAL = 'critical';
    public const string LEVEL_WARNING = 'warning';
    public const string LEVEL_OK = 'ok';

    public function __construct(
        private readonly SettingsService $settingsService,
    ) {}

    /**
     * @param array<string, mixed> $overview
     * @return array{
     *     level: string,
     *     level_label: string,
     *     count: int,
     *     critical_count: int,
     *     warning_count: int,
     *     items: list<array{
     *         key: string,
     *         level: string,
     *         level_label: string,
     *         title: string,
     *         message: string,
     *         url: string
     *     }>,
     *     thresholds: array{backup_max_age_days: int, disk_used_percent: int}
     * }
     */
    public function evaluate(array $overview, ?Carbon $now = null): array
    {
        $thresholds = $this->settingsService->observabilityThresholds();
        $critical = [];
        $warnings = [];
        $tasks = is_array($overview['tasks'] ?? null) ? $overview['tasks'] : [];

        foreach ($tasks as $task) {
            if (!is_array($task)) {
                continue;
            }

            $key = is_string($task['key'] ?? null) ? trim($task['key']) : '';
            $label = is_string($task['label'] ?? null) && trim($task['label']) !== ''
                ? trim($task['label'])
                : $key;
            $status = is_string($task['status'] ?? null) ? $task['status'] : 'never';
            $message = is_string($task['message'] ?? null) ? trim($task['message']) : '';

            if ($status === TaskStatusService::STATUS_ERROR) {
                $critical[] = $this->item(
                    'cron-error-' . $key,
                    self::LEVEL_CRITICAL,
                    'Ошибка cron-задачи «' . $label . '»',
                    $message !== '' ? $message : 'Задача завершилась с ошибкой.',
                );
            } elseif ($status === 'never' || $status === '') {
                $command = is_string($task['command'] ?? null) && trim($task['command']) !== ''
                    ? trim($task['command'])
                    : null;
                $warnings[] = $this->item(
                    'cron-never-' . $key,
                    self::LEVEL_WARNING,
                    'Cron-задача «' . $label . '» ещё не запускалась',
                    $command !== null
                        ? 'Запустите ' . $command . ' или добавьте задачу в cron.'
                        : 'Запустите задачу из cron.',
                );
            }
        }

        $permissionProblems = (int) ($overview['permission_problems'] ?? 0);

        if ($permissionProblems > 0) {
            $paths = [];
            $permissions = is_array($overview['permissions'] ?? null) ? $overview['permissions'] : [];

            foreach ($permissions as $permission) {
                if (!is_array($permission) || ($permission['ok'] ?? true) !== false) {
                    continue;
                }

                $label = is_string($permission['label'] ?? null) ? trim($permission['label']) : '';
                $path = is_string($permission['path'] ?? null) ? trim($permission['path']) : '';
                $paths[] = $path !== '' ? ($label !== '' ? $label . ' (' . $path . ')' : $path) : $label;
            }

            $critical[] = $this->item(
                'permissions',
                self::LEVEL_CRITICAL,
                'Недостаточно прав на запись',
                'Проблемных путей: ' . $permissionProblems
                    . ($paths !== [] ? ': ' . implode(', ', array_filter($paths)) : '') . '.',
            );
        }

        $php = is_array($overview['php'] ?? null) ? $overview['php'] : [];
        $missingRequired = (int) ($php['missing_required'] ?? 0);

        if ($missingRequired > 0) {
            $names = [];
            $extensions = is_array($php['extensions'] ?? null) ? $php['extensions'] : [];

            foreach ($extensions as $extension) {
                if (!is_array($extension)
                    || ($extension['required'] ?? false) !== true
                    || ($extension['loaded'] ?? true) !== false
                ) {
                    continue;
                }

                $name = is_string($extension['name'] ?? null) ? trim($extension['name']) : '';
                $code = is_string($extension['extension'] ?? null) ? trim($extension['extension']) : '';

                if ($name !== '' || $code !== '') {
                    $names[] = $name !== '' ? $name . ($code !== '' ? ' (' . $code . ')' : '') : $code;
                }
            }

            $critical[] = $this->item(
                'php-extensions',
                self::LEVEL_CRITICAL,
                'Не загружены обязательные расширения PHP',
                'Отсутствует расширений: ' . $missingRequired
                    . ($names !== [] ? ': ' . implode(', ', $names) : '') . '.',
            );
        }

        $disk = is_array($overview['disk'] ?? null) ? $overview['disk'] : [];
        $usedPercent = is_int($disk['used_percent'] ?? null) ? $disk['used_percent'] : null;

        if ($usedPercent !== null && $usedPercent >= $thresholds['disk_used_percent']) {
            $free = is_string($disk['free'] ?? null) ? $disk['free'] : 'н/д';
            $total = is_string($disk['total'] ?? null) ? $disk['total'] : 'н/д';
            $critical[] = $this->item(
                'disk',
                self::LEVEL_CRITICAL,
                'Мало свободного места на диске',
                sprintf(
                    'Занято %d%% при пороге %d%% (свободно %s из %s).',
                    $usedPercent,
                    $thresholds['disk_used_percent'],
                    $free,
                    $total,
                ),
            );
        }

        $backups = is_array($overview['backups'] ?? null) ? $overview['backups'] : [];
        $latestBackup = is_array($backups['latest'] ?? null) ? $backups['latest'] : null;

        if ($latestBackup === null) {
            $warnings[] = $this->item(
                'backup-none',
                self::LEVEL_WARNING,
                'Свежие резервные копии отсутствуют',
                'Архивов backup-*.zip нет. Запустите php bin/backup.php --quiet из cron.',
            );
        } else {
            $backupAgeDays = $this->backupAgeDays($latestBackup, $now);

            if ($backupAgeDays !== null && $backupAgeDays > $thresholds['backup_max_age_days']) {
                $warnings[] = $this->item(
                    'backup-stale',
                    self::LEVEL_WARNING,
                    'Резервная копия устарела',
                    sprintf(
                        'Последнему архиву %d дн. при пороге %d дн. Проверьте cron-задачу резервного копирования.',
                        $backupAgeDays,
                        $thresholds['backup_max_age_days'],
                    ),
                );
            }
        }

        $items = array_merge($critical, $warnings);
        $criticalCount = count($critical);
        $warningCount = count($warnings);
        $level = $criticalCount > 0
            ? self::LEVEL_CRITICAL
            : ($warningCount > 0 ? self::LEVEL_WARNING : self::LEVEL_OK);

        return [
            'level' => $level,
            'level_label' => match ($level) {
                self::LEVEL_CRITICAL => 'Критично',
                self::LEVEL_WARNING => 'Требует внимания',
                default => 'Всё в порядке',
            },
            'count' => count($items),
            'critical_count' => $criticalCount,
            'warning_count' => $warningCount,
            'items' => $items,
            'thresholds' => $thresholds,
        ];
    }

    /**
     * @param array<string, mixed> $latestBackup
     */
    private function backupAgeDays(array $latestBackup, ?Carbon $now): ?int
    {
        if (!is_string($latestBackup['modified_at_iso'] ?? null)) {
            return null;
        }

        try {
            $modifiedAt = Carbon::parse($latestBackup['modified_at_iso']);
        } catch (\Throwable) {
            return null;
        }

        $now ??= Carbon::now();

        return intdiv(max(0, $now->getTimestamp() - $modifiedAt->getTimestamp()), 86400);
    }

    /**
     * @return array{
     *     key: string,
     *     level: string,
     *     level_label: string,
     *     title: string,
     *     message: string,
     *     url: string
     * }
     */
    private function item(string $key, string $level, string $title, string $message): array
    {
        return [
            'key' => $key,
            'level' => $level,
            'level_label' => $level === self::LEVEL_CRITICAL ? 'Критично' : 'Внимание',
            'title' => $title,
            'message' => $message,
            'url' => '/admin/system',
        ];
    }
}
