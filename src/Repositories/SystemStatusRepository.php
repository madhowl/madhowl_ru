<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Database\Connection;
use Throwable;

final class SystemStatusRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function driver(): string
    {
        return $this->connection->getDriverName();
    }

    public function databaseName(): string
    {
        return (string) $this->connection->getDatabaseName();
    }

    public function databaseSizeBytes(): ?int
    {
        $driver = $this->driver();

        if ($driver === 'sqlite') {
            $database = $this->databaseName();

            if ($database === '' || $database === ':memory:') {
                return 0;
            }

            $bytes = 0;

            foreach ([$database, $database . '-wal'] as $path) {
                if (!is_file($path) || is_link($path)) {
                    continue;
                }

                $size = @filesize($path);

                if ($size !== false) {
                    $bytes += $size;
                }
            }

            return $bytes;
        }

        if ($driver === 'mysql') {
            try {
                $row = $this->connection->selectOne(
                    'SELECT COALESCE(SUM(data_length + index_length), 0) AS size '
                    . 'FROM information_schema.tables WHERE table_schema = ?',
                    [$this->databaseName()],
                );

                if ($row === null) {
                    return 0;
                }

                $data = (array) $row;

                return (int) ($data['size'] ?? 0);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}
