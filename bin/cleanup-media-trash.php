<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Services\MediaThumbnailService;
use App\Services\MediaTrashService;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);
$options = getopt('', ['dry-run']);
$dryRun = isset($options['dry-run']);

$service = new MediaTrashService($basePath, new MediaThumbnailService($basePath));
$expired = $service->purgeExpired($dryRun);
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
