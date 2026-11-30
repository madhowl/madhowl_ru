<?php

declare(strict_types=1);

namespace App\Core;

use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;

final class Database
{
    public static function boot(string $basePath): Capsule
    {
        $driver = $_ENV['DB_CONNECTION'] ?? 'mysql';

        $config = [
            'driver' => $driver,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ];

        if ($driver === 'sqlite') {
            $dbPath = $_ENV['DB_DATABASE'] ?? '/storage/database.sqlite';

            if ($dbPath !== ':memory:' && !str_starts_with($dbPath, $basePath)) {
                $isAbsolute = str_starts_with($dbPath, '/')
                    || preg_match('/^[A-Za-z]:[\\\\\\/]/', $dbPath) === 1;

                if (!$isAbsolute || !is_dir(dirname($dbPath))) {
                    $dbPath = rtrim($basePath, '/') . '/' . ltrim($dbPath, '/');
                }
            }

            $config['database'] = $dbPath;
            $config['foreign_key_constraints'] = true;
        } elseif ($driver === 'mysql') {
            $config += [
                'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
                'port' => $_ENV['DB_PORT'] ?? '3306',
                'database' => $_ENV['DB_DATABASE'] ?? '',
                'username' => $_ENV['DB_USERNAME'] ?? 'root',
                'password' => $_ENV['DB_PASSWORD'] ?? '',
            ];
        } else {
            throw new InvalidArgumentException("Unsupported DB driver: {$driver}");
        }

        $capsule = new Capsule();
        $capsule->addConnection($config);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        if ($driver === 'sqlite') {
            $connection = $capsule->getConnection();
            $connection->statement('PRAGMA journal_mode = WAL;');
            $connection->statement('PRAGMA synchronous = NORMAL;');
            $connection->statement('PRAGMA busy_timeout = 5000;');
        }

        return $capsule;
    }
}
