<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Schema;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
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

            foreach (['users', 'categories', 'articles', 'tags', 'article_category', 'article_tag', 'pages', 'settings', 'books', 'book_chapters', 'content_views', 'redirects', 'not_found_logs'] as $table) {
                self::assertTrue($schema->hasTable($table), "Таблица {$table} не создана.");
            }

            self::assertTrue($schema->hasColumn('articles', 'deleted_at'));
            self::assertTrue($schema->hasColumn('pages', 'deleted_at'));
        } finally {
            @unlink($path);
            @unlink($path . '-wal');
            @unlink($path . '-shm');
        }
    }

    public function testSchemaAddsSoftDeleteColumnsToExistingArticlesAndPages(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = $capsule->getConnection()->getSchemaBuilder();
        $schema->create('users', static function (Blueprint $table): void {
            $table->id();
        });
        $schema->create('articles', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('author_id');
        });
        $schema->create('pages', static function (Blueprint $table): void {
            $table->id();
        });

        self::assertFalse($schema->hasColumn('articles', 'deleted_at'));
        self::assertFalse($schema->hasColumn('pages', 'deleted_at'));

        Schema::create($capsule);
        Schema::create($capsule);

        self::assertTrue($schema->hasColumn('articles', 'deleted_at'));
        self::assertTrue($schema->hasColumn('pages', 'deleted_at'));
    }
}
