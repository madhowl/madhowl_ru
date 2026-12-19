<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class MySqlDumpService
{
    private const int INSERT_BATCH_SIZE = 100;

    /**
     * @return array{tables: int, rows: int}
     */
    public function dump(PDO $pdo, string $path): array
    {
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть файл дампа для записи: ' . $path);
        }

        try {
            $pdo->beginTransaction();

            self::write($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

            $tables = $this->listTables($pdo);
            $rows = 0;

            foreach ($tables as $table) {
                $quotedTable = self::quoteIdentifier($table);
                $createStatement = $pdo->query('SHOW CREATE TABLE ' . $quotedTable);

                if ($createStatement === false) {
                    throw new RuntimeException('Не удалось получить структуру таблицы: ' . $table);
                }

                $createRow = $createStatement->fetch(PDO::FETCH_NUM);
                $createStatement->closeCursor();

                if (!is_array($createRow) || !is_string($createRow[1] ?? null)) {
                    throw new RuntimeException('Пустой ответ SHOW CREATE TABLE для: ' . $table);
                }

                self::write(
                    $handle,
                    'DROP TABLE IF EXISTS ' . $quotedTable . ";\n" . $createRow[1] . ";\n\n",
                );

                $rows += $this->dumpTableRows($pdo, $handle, $table, $quotedTable);
            }

            $pdo->commit();
            self::write($handle, "SET FOREIGN_KEY_CHECKS=1;\n");

            return [
                'tables' => count($tables),
                'rows' => $rows,
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $exception;
        } finally {
            fclose($handle);
        }
    }

    public static function formatLiteral(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Недопустимое числовое значение для SQL-дампа.');
            }

            return (string) $value;
        }

        if (is_string($value)) {
            return "'" . strtr($value, [
                '\\' => '\\\\',
                "\0" => '\\0',
                "\n" => '\\n',
                "\r" => '\\r',
                "'" => "\\'",
                "\x1a" => '\\Z',
            ]) . "'";
        }

        throw new InvalidArgumentException('Неподдерживаемый тип значения для SQL-дампа: ' . get_debug_type($value));
    }

    public static function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * @return list<string>
     */
    private function listTables(PDO $pdo): array
    {
        $statement = $pdo->query('SHOW FULL TABLES');

        if ($statement === false) {
            throw new RuntimeException('Не удалось получить список таблиц MySQL.');
        }

        $tables = [];

        while ($row = $statement->fetch(PDO::FETCH_NUM)) {
            if (($row[1] ?? null) !== 'BASE TABLE') {
                continue;
            }

            $tables[] = (string) $row[0];
        }

        sort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * @param resource $handle
     */
    private function dumpTableRows(PDO $pdo, $handle, string $table, string $quotedTable): int
    {
        $statement = $pdo->query('SELECT * FROM ' . $quotedTable);

        if ($statement === false) {
            throw new RuntimeException('Не удалось прочитать данные таблицы: ' . $table);
        }

        $columns = [];

        for ($i = 0; $i < $statement->columnCount(); ++$i) {
            $metadata = $statement->getColumnMeta($i);
            $name = is_array($metadata) ? ($metadata['name'] ?? null) : null;

            if (!is_string($name) || $name === '') {
                $statement->closeCursor();

                throw new RuntimeException('Не удалось определить колонки таблицы: ' . $table);
            }

            $columns[] = self::quoteIdentifier($name);
        }

        $columnList = implode(', ', $columns);
        $rows = 0;
        $batch = [];

        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            ++$rows;
            $values = [];

            foreach ($row as $value) {
                $values[] = self::formatLiteral($value);
            }

            $batch[] = '(' . implode(', ', $values) . ')';

            if (count($batch) >= self::INSERT_BATCH_SIZE) {
                self::writeInsert($handle, $quotedTable, $columnList, $batch);
                $batch = [];
            }
        }

        $statement->closeCursor();

        if ($batch !== []) {
            self::writeInsert($handle, $quotedTable, $columnList, $batch);
        }

        return $rows;
    }

    /**
     * @param resource $handle
     * @param list<string> $batch
     */
    private static function writeInsert($handle, string $quotedTable, string $columnList, array $batch): void
    {
        self::write(
            $handle,
            'INSERT INTO ' . $quotedTable . ' (' . $columnList . ") VALUES\n  "
            . implode(",\n  ", $batch)
            . ";\n\n",
        );
    }

    /**
     * @param resource $handle
     */
    private static function write($handle, string $data): void
    {
        $written = fwrite($handle, $data);

        if ($written === false || $written !== strlen($data)) {
            throw new RuntimeException('Не удалось записать SQL-дамп.');
        }
    }
}
