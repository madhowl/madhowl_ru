<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Core\Database;
use App\Core\Schema;
use Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);

$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();

$options = getopt('', ['driver::', 'database::', 'seed::', 'fresh']);

$overrides = [];

if (isset($options['driver']) && is_string($options['driver'])) {
    $overrides['driver'] = $options['driver'];
}

if (isset($options['database']) && is_string($options['database'])) {
    $overrides['database'] = $options['database'];
}

$capsule = Database::boot($basePath, $overrides);
$driver = (string) ($overrides['driver'] ?? $_ENV['DB_CONNECTION'] ?? 'mysql');

Schema::create($capsule, isset($options['fresh']));

echo "Схема создана ({$driver}).\n";

$seed = $options['seed'] ?? null;
if (is_string($seed) && $seed !== '') {
    $seedPath = str_starts_with($seed, '/') ? $seed : $basePath . '/' . $seed;

    if (!is_file($seedPath)) {
        fwrite(STDERR, "Файл сида не найден: {$seedPath}\n");
        exit(1);
    }

    if ($driver !== 'sqlite') {
        fwrite(STDERR, "Импорт сида через bin/db-init.php поддерживается только для SQLite. Для MySQL используйте mysql < sql/seed_....sql\n");
        exit(1);
    }

    $sql = (string) file_get_contents($seedPath);
    $sql = str_replace(['\\n', '\\r'], ["\n", "\r"], $sql);

    $capsule->getConnection()->getPdo()->exec($sql);

    echo "Сид импортирован: {$seed}\n";
}
