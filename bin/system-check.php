<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Database;
use App\Core\Logger;
use App\Repositories\SystemStatusRepository;
use App\Services\SystemCheckHistoryService;
use App\Services\SystemStatusService;
use App\Services\TaskStatusService;
use Dotenv\Dotenv;
use Illuminate\Support\Carbon;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);
$dryRun = false;
$quiet = false;
$showHelp = false;

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help') {
        $showHelp = true;
        continue;
    }

    if ($argument === '--dry-run') {
        $dryRun = true;
        continue;
    }

    if ($argument === '--quiet') {
        $quiet = true;
        continue;
    }

    fwrite(STDERR, "Неизвестная опция: {$argument}\n");
    exit(1);
}

if ($showHelp) {
    echo usageText();
    exit(0);
}

$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();

$siteConfig = require $basePath . '/config/site.php';
$observability = is_array($siteConfig['observability'] ?? null) ? $siteConfig['observability'] : [];
$historyDirectory = envValue('SYSTEM_CHECK_HISTORY_DIR', '');
$history = new SystemCheckHistoryService(
    $basePath,
    $historyDirectory !== '' ? $historyDirectory : null,
    (int) ($observability['history_retention_days'] ?? SystemCheckHistoryService::DEFAULT_RETENTION_DAYS),
    (int) ($observability['history_max_records'] ?? SystemCheckHistoryService::DEFAULT_MAX_RECORDS),
);
$taskStatus = new TaskStatusService($basePath, envValue('TASK_STATUS_DIR', 'storage/cache/task-status'));
$logger = new Logger($basePath);
$startedAt = Carbon::now();
$overview = [];
$snapshot = [];

try {
    $capsule = Database::boot($basePath);
    $statusService = new SystemStatusService(
        $basePath,
        new SystemStatusRepository($capsule->getConnection()),
        $taskStatus,
        envValue('BACKUP_DIR', 'storage/backups'),
        $logger,
    );
    $overview = $statusService->overview();
    $snapshot = $history->buildSnapshot($overview, $startedAt);

    if (!$dryRun && !$history->append($snapshot)) {
        throw new RuntimeException('Не удалось записать снимок в историю проверок.');
    }
} catch (Throwable $exception) {
    $taskStatus->failure(
        TaskStatusService::TASK_SYSTEM_CHECK,
        'Ошибка системной проверки: ' . $exception->getMessage(),
        $startedAt,
    );
    $logger->exception($exception, 'Ошибка системной проверки');
    fwrite(STDERR, 'Ошибка системной проверки: ' . $exception->getMessage() . "\n");
    exit(1);
}

$finishedAt = Carbon::now();

if (!$dryRun) {
    $taskStatus->success(
        TaskStatusService::TASK_SYSTEM_CHECK,
        sprintf(
            'Снимок записан: БД %s, свободно %s, бэкап %s, ошибок cron %d.',
            is_string($overview['database']['size'] ?? null) ? $overview['database']['size'] : 'н/д',
            is_string($overview['disk']['free'] ?? null) ? $overview['disk']['free'] : 'н/д',
            $snapshot['backup_age_days'] === null ? 'нет' : $snapshot['backup_age_days'] . ' дн.',
            $snapshot['cron_errors'],
        ),
        $startedAt,
        $finishedAt,
    );
}

if (!$quiet) {
    echo $dryRun
        ? "Пробный запуск системной проверки (history.jsonl не изменяется):\n"
        : "Снимок системной проверки записан:\n";
    echo sprintf(
        "  БД: %s\n  Свободно на диске: %s (%s%% занято)\n  Бэкап: %s\n  Ошибок cron: %d\n  Проблем прав: %d\n  Нет обязательных расширений: %d\n",
        is_string($overview['database']['size'] ?? null) ? $overview['database']['size'] : 'н/д',
        is_string($overview['disk']['free'] ?? null) ? $overview['disk']['free'] : 'н/д',
        $snapshot['disk_used_percent'] === null ? 'н/д' : (string) $snapshot['disk_used_percent'],
        $snapshot['backup_age_days'] === null ? 'нет данных' : $snapshot['backup_age_days'] . ' дн.',
        $snapshot['cron_errors'],
        $snapshot['permission_problems'],
        $snapshot['missing_required_extensions'],
    );
    echo '  История: ' . $history->historyPath() . "\n";
}

exit(0);

function envValue(string $key, string $default): string
{
    $value = getenv($key);

    if ($value !== false && $value !== '') {
        return $value;
    }

    if (array_key_exists($key, $_ENV) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }

    return $default;
}

function usageText(): string
{
    return <<<'TEXT'
        Проверяет состояние системы и сохраняет снимок для динамики дашборда.

        Использование: php bin/system-check.php [опции]

        Опции:
          --dry-run   Показать показатели без записи в историю и без маркера cron
          --quiet     Не выводить подробности успешного запуска
          --help      Показать эту справку

        TEXT;
}
