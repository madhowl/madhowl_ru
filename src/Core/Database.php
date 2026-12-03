<?php

declare(strict_types=1);

namespace App\Core;

use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;
use RuntimeException;

final class Database
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function boot(string $basePath, array $overrides = []): Capsule
    {
        $driver = (string) ($overrides['driver'] ?? self::env('DB_CONNECTION', 'mysql'));

        $config = [
            'driver' => $driver,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ];

        if ($driver === 'sqlite') {
            $dbPath = (string) ($overrides['database'] ?? self::env('DB_DATABASE', '/storage/database.sqlite'));
            $dbPath = self::resolveSqlitePath($basePath, $dbPath);

            if ($dbPath !== ':memory:' && !is_dir(dirname($dbPath))) {
                if (!mkdir(dirname($dbPath), 0o775, true) && !is_dir(dirname($dbPath))) {
                    throw new RuntimeException('Не удалось создать каталог SQLite: ' . dirname($dbPath));
                }
            }

            if ($dbPath !== ':memory:' && !is_file($dbPath) && !touch($dbPath)) {
                throw new RuntimeException('Не удалось создать файл SQLite: ' . $dbPath);
            }

            $config['database'] = $dbPath;
            $config['foreign_key_constraints'] = true;
        } elseif ($driver === 'mysql') {
            $config += [
                'host' => $overrides['host'] ?? self::env('DB_HOST', '127.0.0.1'),
                'port' => $overrides['port'] ?? self::env('DB_PORT', '3306'),
                'database' => $overrides['database'] ?? self::env('DB_DATABASE', ''),
                'username' => $overrides['username'] ?? self::env('DB_USERNAME', 'root'),
                'password' => $overrides['password'] ?? self::env('DB_PASSWORD', ''),
            ];
        } else {
            throw new InvalidArgumentException("Unsupported DB driver: {$driver}");
        }

        $capsule = new Capsule();
        $capsule->addConnection($config);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        if ($driver === 'sqlite' && $config['database'] !== ':memory:') {
            $connection = $capsule->getConnection();
            $connection->statement('PRAGMA journal_mode = WAL;');
            $connection->statement('PRAGMA synchronous = NORMAL;');
            $connection->statement('PRAGMA busy_timeout = 5000;');
        }

        return $capsule;
    }

    private static function env(string $key, mixed $default = null): mixed
    {
        $value = getenv($key);

        if ($value !== false && $value !== '') {
            return $value;
        }

        if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }

        return $_ENV[$key] ?? $default;
    }

    private static function resolveSqlitePath(string $basePath, string $dbPath): string
    {
        if ($dbPath === ':memory:') {
            return $dbPath;
        }

        $basePath = rtrim($basePath, '/\\');
        $isAbsolute = str_starts_with($dbPath, '/')
            || str_starts_with($dbPath, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $dbPath) === 1;

        if (str_starts_with($dbPath, $basePath)) {
            return $dbPath;
        }

        if ($isAbsolute && is_dir(dirname($dbPath))) {
            return $dbPath;
        }

        return $basePath . '/' . ltrim($dbPath, '/\\');
    }
}
