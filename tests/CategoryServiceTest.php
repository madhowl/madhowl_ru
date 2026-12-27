<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use App\Models\User;
use App\Repositories\CategoryRepository;
use App\Services\CategoryService;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class CategoryServiceTest extends TestCase
{
    private Capsule $capsule;
    private CategoryService $service;

    protected function setUp(): void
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

        Schema::create($capsule, true);

        $this->capsule = $capsule;
        $this->service = new CategoryService(new CategoryRepository());
    }

    public function testTreePathsAndDescendants(): void
    {
        $root = $this->category('PHP', 'php');
        $child = $this->category('Laravel', 'laravel', $root->id);
        $grandchild = $this->category('Eloquent', 'eloquent', $child->id);

        self::assertSame('php/laravel/eloquent', $this->service->buildPath($grandchild));
        self::assertSame('/categories/php/laravel/eloquent', $this->service->buildUrl($grandchild));

        $tree = $this->service->getTreeWithUrls();
        self::assertCount(1, $tree);
        self::assertSame('php', $tree->first()->slug);
        self::assertSame('/categories/php', $tree->first()->getAttribute('url'));
        self::assertCount(1, $tree->first()->children);

        self::assertEqualsCanonicalizing(
            [$root->id, $child->id, $grandchild->id],
            $this->service->getDescendantIdsWithSelf($root)
        );

        $options = $this->service->getFlatOptions();
        self::assertSame(['PHP', 'Laravel', 'Eloquent'], array_column($options, 'name'));
        self::assertSame([0, 1, 2], array_column($options, 'depth'));

        $flat = $this->service->getFlatTreeWithUrls();
        self::assertSame(
            ['PHP', 'Laravel', 'Eloquent'],
            array_map(static fn(Category $category): string => (string) $category->name, $flat),
        );
        self::assertSame(3, $this->service->countAll());
    }

    public function testCycleIsRejected(): void
    {
        $root = $this->category('PHP', 'php');
        $child = $this->category('Laravel', 'laravel', $root->id);

        $root->parent_id = $child->id;

        $this->expectException(DomainException::class);

        $this->service->save($root);
    }

    public function testDeletingParentKeepsChildAsRoot(): void
    {
        $root = $this->category('PHP', 'php');
        $child = $this->category('Laravel', 'laravel', $root->id);

        $this->service->delete($root);

        $child = $this->service->getById($child->id);

        self::assertNotNull($child);
        self::assertNull($child->parent_id);
    }

    public function testTreeAndArticleCategoryDataUseConstantQueries(): void
    {
        $root = $this->category('PHP', 'php');
        $child = $this->category('Laravel', 'laravel', $root->id);
        $grandchild = $this->category('Eloquent', 'eloquent', $child->id);

        $user = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        foreach (['first', 'second', 'third'] as $slug) {
            $article = Article::query()->create([
                'author_id' => $user->id,
                'title' => 'Статья ' . $slug,
                'slug' => $slug,
                'content' => 'Текст',
                'status' => ArticleStatus::Published,
                'published_at' => null,
            ]);
            $article->categories()->attach($grandchild->id);
        }

        $connection = $this->capsule->getConnection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        $tree = $this->service->getTreeWithUrls();

        self::assertCount(1, $tree);
        self::assertCount(1, $connection->getQueryLog());

        $articles = Article::query()->with('categories')->get();
        $connection->flushQueryLog();

        $this->service->attachCategoryDataToArticles($articles);

        self::assertCount(0, $connection->getQueryLog());
        self::assertSame(
            '/categories/php/laravel/eloquent',
            $articles->first()?->getAttribute('category')['url']
        );
    }

    public function testAdminOptionsAndLinkedArticleCountIncludeTrashedArticles(): void
    {
        $root = $this->category('PHP', 'php');
        $child = $this->category('Laravel', 'laravel', $root->id);

        $user = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $first = Article::query()->create([
            'author_id' => $user->id,
            'title' => 'Активная статья',
            'slug' => 'active-article',
            'content' => 'Текст',
            'status' => ArticleStatus::Draft,
        ]);
        $first->categories()->attach($root->id);

        $second = Article::query()->create([
            'author_id' => $user->id,
            'title' => 'Удалённая статья',
            'slug' => 'trashed-article',
            'content' => 'Текст',
            'status' => ArticleStatus::Draft,
        ]);
        $second->categories()->attach([$root->id, $child->id]);
        $second->delete();

        $options = $this->service->getFlatOptionsWithArticleCounts();

        self::assertSame(['PHP', 'Laravel'], array_column($options, 'name'));
        self::assertSame([2, 1], array_column($options, 'articles_count'));
        self::assertSame([0, 1], array_column($options, 'depth'));
        self::assertSame(2, $this->service->countLinkedArticles($root));
        self::assertSame(1, $this->service->countLinkedArticles($child));
    }

    private function category(string $name, string $slug, ?int $parentId = null): Category
    {
        $category = new Category([
            'name' => $name,
            'slug' => $slug,
            'parent_id' => $parentId,
        ]);

        $this->service->save($category);

        return $category;
    }
}
