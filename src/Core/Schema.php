<?php

declare(strict_types=1);

namespace App\Core;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

final class Schema
{
    private const array TABLES = [
        'admin_actions',
        'article_category',
        'article_tag',
        'articles',
        'book_chapters',
        'books',
        'categories',
        'content_revisions',
        'content_views',
        'not_found_logs',
        'pages',
        'redirects',
        'settings',
        'tags',
        'users',
    ];

    /**
     * @return list<string>
     */
    public static function tables(): array
    {
        return self::TABLES;
    }

    public static function create(Capsule $capsule, bool $fresh = false): void
    {
        $schema = $capsule->getConnection()->getSchemaBuilder();

        if ($fresh) {
            $schema->disableForeignKeyConstraints();

            foreach (self::TABLES as $table) {
                $schema->dropIfExists($table);
            }

            $schema->enableForeignKeyConstraints();
        }

        if (!$schema->hasTable('users')) {
            $schema->create('users', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password_hash');
                $table->string('role', 20)->default('admin');
                $table->timestamps();
            });
        } else {
            self::upgradeUsers($schema);
        }

        if (!$schema->hasTable('admin_actions')) {
            $schema->create('admin_actions', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name');
                $table->string('user_email');
                $table->string('action', 100);
                $table->string('entity_type', 50)->nullable();
                $table->unsignedBigInteger('entity_id')->nullable();
                $table->string('label', 255)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();

                $table->index(['created_at', 'id'], 'idx_admin_actions_created');
                $table->index('action', 'idx_admin_actions_action');
                $table->index(['entity_type', 'entity_id'], 'idx_admin_actions_entity');
                $table->index('user_id', 'idx_admin_actions_user');
                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }

        if (!$schema->hasTable('categories')) {
            $schema->create('categories', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->string('name');
                $table->string('slug')->unique();
                $table->text('description')->nullable();
                $table->string('meta_title')->nullable();
                $table->string('meta_description', 512)->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->index(['parent_id', 'sort_order', 'name'], 'idx_categories_parent_sort');
                $table->foreign('parent_id')
                    ->references('id')
                    ->on('categories')
                    ->nullOnDelete();
            });
        }

        if (!$schema->hasTable('articles')) {
            $schema->create('articles', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('author_id');
                $table->string('title');
                $table->string('slug')->unique();
                $table->text('excerpt')->nullable();
                $table->longText('content')->nullable();
                $table->string('cover_path', 512)->nullable();
                $table->string('status', 20);
                $table->dateTime('published_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['status', 'published_at'], 'idx_articles_status_published');
                $table->index('deleted_at', 'idx_articles_deleted_at');
                $table->foreign('author_id')
                    ->references('id')
                    ->on('users');
            });
        } else {
            self::upgradeArticles($schema);
        }

        if (!$schema->hasTable('books')) {
            $schema->create('books', static function (Blueprint $table): void {
                $table->id();
                $table->string('type', 20);
                $table->unsignedBigInteger('author_id');
                $table->string('title');
                $table->string('slug');
                $table->string('subtitle')->nullable();
                $table->text('annotation')->nullable();
                $table->string('cover_path', 512)->nullable();
                $table->string('status', 20);
                $table->dateTime('published_at')->nullable();
                $table->integer('sort_order')->default(0);
                $table->string('meta_description', 512)->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index('slug', 'idx_books_slug');
                $table->index(['type', 'status', 'published_at'], 'idx_books_type_status_published');
                $table->index(['status', 'published_at'], 'idx_books_status_published');
                $table->index('deleted_at', 'idx_books_deleted_at');
                $table->foreign('author_id')
                    ->references('id')
                    ->on('users');
            });
        }

        if (!$schema->hasTable('book_chapters')) {
            $schema->create('book_chapters', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('book_id');
                $table->string('title');
                $table->string('slug');
                $table->longText('content')->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['book_id', 'sort_order'], 'idx_book_chapters_book_sort');
                $table->index(['book_id', 'slug'], 'idx_book_chapters_book_slug');
                $table->index('deleted_at', 'idx_book_chapters_deleted_at');
                $table->foreign('book_id')
                    ->references('id')
                    ->on('books')
                    ->cascadeOnDelete();
            });
        }

        if (!$schema->hasTable('tags')) {
            $schema->create('tags', static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('slug')->unique();
                $table->text('description')->nullable();
                $table->string('meta_title')->nullable();
                $table->string('meta_description', 512)->nullable();
                $table->timestamps();
            });
        }

        if (!$schema->hasTable('article_category')) {
            $schema->create('article_category', static function (Blueprint $table): void {
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('category_id');
                $table->primary(['article_id', 'category_id']);
                $table->index('category_id');

                $table->foreign('article_id')
                    ->references('id')
                    ->on('articles')
                    ->cascadeOnDelete();
                $table->foreign('category_id')
                    ->references('id')
                    ->on('categories')
                    ->cascadeOnDelete();
            });
        }

        if (!$schema->hasTable('article_tag')) {
            $schema->create('article_tag', static function (Blueprint $table): void {
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('tag_id');
                $table->primary(['article_id', 'tag_id']);
                $table->index('tag_id');

                $table->foreign('article_id')
                    ->references('id')
                    ->on('articles')
                    ->cascadeOnDelete();
                $table->foreign('tag_id')
                    ->references('id')
                    ->on('tags')
                    ->cascadeOnDelete();
            });
        }

        if (!$schema->hasTable('pages')) {
            $schema->create('pages', static function (Blueprint $table): void {
                $table->id();
                $table->string('title');
                $table->string('slug')->unique();
                $table->longText('content')->nullable();
                $table->string('meta_description', 512)->nullable();
                $table->boolean('show_in_footer')->default(false);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['show_in_footer', 'sort_order'], 'idx_pages_footer_sort');
                $table->index('deleted_at', 'idx_pages_deleted_at');
            });
        } else {
            self::upgradePages($schema);
        }

        if (!$schema->hasTable('settings')) {
            $schema->create('settings', static function (Blueprint $table): void {
                $table->id();
                $table->string('name')->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }

        if (!$schema->hasTable('content_revisions')) {
            $schema->create('content_revisions', static function (Blueprint $table): void {
                $table->id();
                $table->string('revisionable_type', 20);
                $table->unsignedBigInteger('revisionable_id');
                $table->unsignedInteger('revision_number');
                $table->longText('snapshot');
                $table->timestamps();

                $table->unique(
                    ['revisionable_type', 'revisionable_id', 'revision_number'],
                    'content_revisions_target_version_unique'
                );
                $table->index(
                    ['revisionable_type', 'revisionable_id', 'created_at'],
                    'content_revisions_target_created'
                );
            });
        }

        if (!$schema->hasTable('content_views')) {
            $schema->create('content_views', static function (Blueprint $table): void {
                $table->id();
                $table->string('viewable_type', 20);
                $table->unsignedBigInteger('viewable_id');
                $table->date('viewed_on');
                $table->unsignedInteger('view_count')->default(0);
                $table->timestamps();

                $table->unique(
                    ['viewable_type', 'viewable_id', 'viewed_on'],
                    'content_views_target_date_unique',
                );
                $table->index('viewed_on', 'content_views_viewed_on_index');
            });
        }

        if (!$schema->hasTable('redirects')) {
            $schema->create('redirects', static function (Blueprint $table): void {
                $table->id();
                $table->string('source_path')->unique();
                $table->string('target_url', 1024);
                $table->unsignedSmallInteger('status_code')->default(301);
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('hits')->default(0);
                $table->timestamps();

                $table->index('is_active', 'idx_redirects_is_active');
            });
        }

        if (!$schema->hasTable('not_found_logs')) {
            $schema->create('not_found_logs', static function (Blueprint $table): void {
                $table->id();
                $table->string('path')->unique();
                $table->unsignedBigInteger('hits')->default(1);
                $table->dateTime('last_seen_at');
                $table->timestamps();

                $table->index('last_seen_at', 'idx_not_found_logs_last_seen');
            });
        }
    }

    private static function upgradeUsers(Builder $schema): void
    {
        if ($schema->hasColumn('users', 'role')) {
            return;
        }

        $schema->table('users', static function (Blueprint $table): void {
            $table->string('role', 20)->default('admin');
        });
    }

    private static function upgradeArticles(Builder $schema): void
    {
        if ($schema->hasColumn('articles', 'deleted_at')) {
            return;
        }

        $schema->table('articles', static function (Blueprint $table): void {
            $table->softDeletes();
            $table->index('deleted_at', 'idx_articles_deleted_at');
        });
    }

    private static function upgradePages(Builder $schema): void
    {
        if ($schema->hasColumn('pages', 'deleted_at')) {
            return;
        }

        $schema->table('pages', static function (Blueprint $table): void {
            $table->softDeletes();
            $table->index('deleted_at', 'idx_pages_deleted_at');
        });
    }
}
