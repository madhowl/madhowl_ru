<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Database;
use App\Core\Logger;
use App\Services\BackupService;
use App\Services\TaskStatusService;
use Dotenv\Dotenv;
use Illuminate\Support\Carbon;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);
$outputOption = null;
$keepOption = null;
$includeFiles = true;
$quiet = false;
$showHelp = false;

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help') {
        $showHelp = true;
        continue;
    }

    if ($argument === '--db-only') {
        $includeFiles = false;
        continue;
    }

    if ($argument === '--quiet') {
        $quiet = true;
        continue;
    }

    if (str_starts_with($argument, '--output=')) {
        if ($outputOption !== null) {
            fwrite(STDERR, "Опция --output указана несколько раз.\n");
            exit(1);
        }

        $outputOption = substr($argument, strlen('--output='));
        continue;
    }

    if (str_starts_with($argument, '--keep=')) {
        if ($keepOption !== null) {
            fwrite(STDERR, "Опция --keep указана несколько раз.\n");
            exit(1);
        }

        $keepOption = substr($argument, strlen('--keep='));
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

$outputDir = $outputOption !== null
    ? trim($outputOption)
    : envValue('BACKUP_DIR', 'storage/backups');

if ($outputDir === '') {
    fwrite(STDERR, "Укажите каталог резервных копий через --output или BACKUP_DIR.\n");
    exit(1);
}

$keepRaw = $keepOption !== null
    ? trim($keepOption)
    : envValue('BACKUP_KEEP', '7');

if (preg_match('/^[1-9]\d*$/', $keepRaw) !== 1) {
    fwrite(STDERR, "Параметр --keep / BACKUP_KEEP должен быть целым числом больше нуля.\n");
    exit(1);
}

$keep = (int) $keepRaw;
$taskStatus = new TaskStatusService($basePath, envValue('TASK_STATUS_DIR', 'storage/cache/task-status'));
$logger = new Logger($basePath);
$startedAt = Carbon::now();

try {
    $capsule = Database::boot($basePath);
    $service = new BackupService($basePath, $capsule->getConnection());
    $result = $service->create($outputDir, $keep, $includeFiles);
} catch (Throwable $exception) {
    $taskStatus->failure(
        TaskStatusService::TASK_BACKUP,
        'Ошибка резервного копирования: ' . $exception->getMessage(),
        $startedAt,
    );
    $logger->exception($exception, 'Ошибка резервного копирования');
    fwrite(STDERR, 'Ошибка резервного копирования: ' . $exception->getMessage() . "\n");
    exit(1);
}

$taskStatus->success(
    TaskStatusService::TASK_BACKUP,
    sprintf(
        'Архив создан: таблиц %d, строк %d, файлов %d.',
        $result['tables'],
        $result['rows'],
        $result['files'],
    ),
    $startedAt,
);

if (!$quiet) {
    echo "Бэкап создан: {$result['path']}\n";
    echo "Драйвер БД: {$result['driver']}, таблиц: {$result['tables']}, строк: {$result['rows']}, файлов: {$result['files']}\n";

    if ($result['deleted'] !== []) {
        echo 'Удалено старых архивов: ' . count($result['deleted']) . "\n";
    }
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
        Использование: php bin/backup.php [опции]

        Создаёт ZIP-архив с дампом БД и файлами в каталоге резервных копий.

        Опции:
          --output=DIR   Каталог для архивов (по умолчанию BACKUP_DIR или storage/backups)
          --keep=N       Сколько последних архивов хранить (по умолчанию BACKUP_KEEP или 7)
          --db-only      Не включать файлы public/images, public/uploads и storage/media-meta
          --quiet        Не выводить подробности успешного запуска
          --help         Показать эту справку

        TEXT;
}
