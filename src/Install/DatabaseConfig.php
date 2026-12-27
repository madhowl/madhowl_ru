<?php

declare(strict_types=1);

namespace App\Install;

/**
 * Параметры подключения к БД, введённые в установщике.
 */
final class DatabaseConfig
{
    public function __construct(
        public readonly string $driver,
        public readonly string $host,
        public readonly string $port,
        public readonly string $database,
        public readonly string $username,
        public readonly string $password,
    ) {}

    /**
     * @param array<string, mixed> $data
     *
     * @throws InstallException
     */
    public static function fromArray(array $data): self
    {
        $driver = strtolower(trim((string) ($data['driver'] ?? '')));
        $database = trim((string) ($data['database'] ?? ''));

        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new InstallException('Выберите тип базы данных MySQL или SQLite.');
        }

        if ($database === '') {
            throw new InstallException('Укажите имя базы данных или путь к файлу SQLite.');
        }

        $config = new self(
            $driver,
            self::clean((string) ($data['host'] ?? '127.0.0.1')),
            self::clean((string) ($data['port'] ?? '3306')),
            $database,
            self::clean((string) ($data['username'] ?? '')),
            (string) ($data['password'] ?? ''),
        );

        if ($config->driver === 'mysql') {
            if ($config->host === '' || $config->username === '') {
                throw new InstallException('Для MySQL укажите хост и пользователя.');
            }

            if (!ctype_digit($config->port) || (int) $config->port < 1 || (int) $config->port > 65535) {
                throw new InstallException('Порт MySQL должен быть числом от 1 до 65535.');
            }
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $config->password) === 1) {
            throw new InstallException('Пароль базы данных не должен содержать управляющих символов.');
        }

        return $config;
    }

    /**
     * @return array<string, string>
     */
    public function overrides(): array
    {
        if ($this->driver === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => $this->database,
            ];
        }

        return [
            'driver' => 'mysql',
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => $this->username,
            'password' => $this->password,
        ];
    }

    public function label(): string
    {
        if ($this->driver === 'sqlite') {
            return 'SQLite: ' . $this->database;
        }

        return sprintf('MySQL %s:%s / %s', $this->host, $this->port, $this->database);
    }

    private static function clean(string $value): string
    {
        return trim($value);
    }
}
