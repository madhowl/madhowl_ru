<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Database;
use App\Core\Logger;
use App\Repositories\AdminActionRepository;
use App\Services\AdminActionCleanupTask;
use App\Services\TaskStatusService;
use Dotenv\Dotenv;
use Illuminate\Support\Carbon;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);
$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();
$options = getopt('', ['dry-run', 'days:', 'help']);
$help = isset($options['help']);
$dryRun = isset($options['dry-run']);
$daysRaw = $options['days'] ?? AdminActionCleanupTask::DEFAULT_RETENTION_DAYS;

if (is_array($daysRaw)) {
    fwrite(STDERR, "Укажите --days одним числом.\n");
    exit(1);
}

$daysValue = trim((string) $daysRaw);

if (preg_match('/^\d+$/', $daysValue) !== 1 || (int) $daysValue < 1) {
    fwrite(STDERR, "Срок хранения --days должен быть положительным целым числом.\n");
    exit(1);
}

$days = (int) $daysValue;

if ($help) {
    echo "Очистка старых записей журнала действий.\n\n"
        . "Использование:\n"
        . "  php bin/cleanup-admin-actions.php [--days=90] [--dry-run]\n\n"
        . "Опции:\n"
        . "  --days=N    Удалить записи старше N дней (по умолчанию 90)\n"
        . "  --dry-run   Показать количество записей без удаления и без маркера cron\n"
        . "  --help      Показать эту справку\n";
    exit(0);
}

Database::boot($basePath);
$taskStatus = new TaskStatusService(
    $basePath,
    envValue('TASK_STATUS_DIR', 'storage/cache/task-status'),
);
$task = new AdminActionCleanupTask(
    new AdminActionRepository(),
    $taskStatus,
    new Logger($basePath),
);
$startedAt = Carbon::now();

try {
    $count = $task->run($days, $dryRun, $startedAt);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Ошибка очистки журнала действий: ' . $exception->getMessage() . "\n");
    exit(1);
}

if ($dryRun) {
    echo sprintf(
        "Записей журнала действий старше %d дн.: %d (запустите без --dry-run, чтобы удалить).\n",
        $days,
        $count,
    );
    exit(0);
}

echo sprintf("Удалено записей журнала действий старше %d дн.: %d.\n", $days, $count);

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
