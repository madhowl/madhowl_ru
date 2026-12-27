<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Logger;
use App\Services\MediaTrashCleanupTask;
use App\Services\TaskStatusService;
use Dotenv\Dotenv;
use Illuminate\Support\Carbon;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);
$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();
$options = getopt('', ['dry-run']);
$dryRun = isset($options['dry-run']);
$taskStatus = new TaskStatusService(
    $basePath,
    envValue('TASK_STATUS_DIR', 'storage/cache/task-status'),
);
$task = new MediaTrashCleanupTask($basePath, $taskStatus, new Logger($basePath));
$startedAt = Carbon::now();

try {
    $expired = $task->run($dryRun, $startedAt);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Ошибка очистки корзины медиатеки: ' . $exception->getMessage() . "\n");
    exit(1);
}

$count = count($expired);

if ($count === 0) {
    echo "Просроченных файлов в корзине нет.\n";
    exit(0);
}

if ($dryRun) {
    echo "Просрочено файлов в корзине: {$count} (ID: " . implode(', ', $expired) . ").\n";
    echo "Запустите без --dry-run, чтобы удалить их.\n";
    exit(0);
}

echo "Удалено из корзины: {$count}.\n";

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
