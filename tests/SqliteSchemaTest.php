<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Schema;
use PHPUnit\Framework\TestCase;

final class SqliteSchemaTest extends TestCase
{
    public function testSchemaCanBeCreatedAndRebuiltOnSqliteFile(): void
    {
        $path = sys_get_temp_dir() . '/mvc-2026-' . bin2hex(random_bytes(6)) . '.sqlite';

        try {
            $capsule = Database::boot(dirname(__DIR__), [
                'driver' => 'sqlite',
                'database' => $path,
            ]);

            self::assertFileExists($path);

            Schema::create($capsule, true);
            Schema::create($capsule, true);

            $schema = $capsule->getConnection()->getSchemaBuilder();

            foreach (['users', 'categories', 'articles', 'tags', 'article_category', 'article_tag', 'pages', 'settings', 'books', 'book_chapters', 'content_views'] as $table) {
                self::assertTrue($schema->hasTable($table), "Таблица {$table} не создана.");
            }
        } finally {
            @unlink($path);
            @unlink($path . '-wal');
            @unlink($path . '-shm');
        }
    }
}
