<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\ArticleRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class ArticleRepositoryTest extends TestCase
{
    private ArticleRepository $repository;
    private User $user;
    private Category $category;
    private Category $otherCategory;
    private Tag $tag;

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

        $this->repository = new ArticleRepository();

        $this->user = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $this->category = Category::query()->create(['name' => 'PHP', 'slug' => 'php']);
        $this->otherCategory = Category::query()->create(['name' => 'SQL', 'slug' => 'sql']);
        $this->tag = Tag::query()->create(['name' => 'Backend', 'slug' => 'backend']);
    }

    public function testPublishedScopeFiltersDraftsFutureAndArchived(): void
    {
        $past = $this->article('past', ArticleStatus::Published, Carbon::now()->subDay());
        $withoutDate = $this->article('without-date', ArticleStatus::Published, null);
        $this->article('future', ArticleStatus::Published, Carbon::now()->addDay());
        $this->article('draft', ArticleStatus::Draft, null);
        $this->article('archived', ArticleStatus::Archived, Carbon::now()->subDay());

        self::assertSame(2, $this->repository->countPublished());
        self::assertSame($past->id, $this->repository->findPublishedBySlug('past')?->id);
        self::assertSame($withoutDate->id, $this->repository->findPublishedBySlug('without-date')?->id);
        self::assertNull($this->repository->findPublishedBySlug('future'));
        self::assertNull($this->repository->findPublishedBySlug('draft'));
    }

    public function testPaginationKeepsPublishedOrderAndLimits(): void
    {
        $older = $this->article('older', ArticleStatus::Published, Carbon::now()->subDays(2));
        $newer = $this->article('newer', ArticleStatus::Published, Carbon::now()->subDay());
        $this->article('draft', ArticleStatus::Draft, null);

        $page = $this->repository->paginatePublished(1, 1);

        self::assertSame(2, $page->total);
        self::assertSame(2, $page->lastPage());
        self::assertCount(1, $page->items);
        self::assertSame($newer->id, $page->items->first()?->id);

        $second = $this->repository->paginatePublished(2, 1);

        self::assertSame($older->id, $second->items->first()?->id);
        self::assertCount(1, $this->repository->findLatestPublished(1));
    }

    public function testSaveSyncsCategoriesAndTags(): void
    {
        $article = $this->article('relations', ArticleStatus::Draft, null);

        $this->repository->save($article, [$this->category->id], [$this->tag->id]);

        $loaded = $this->repository->findByIdWithRelations($article->id);

        self::assertNotNull($loaded);
        self::assertSame([$this->category->id], $loaded->categories->pluck('id')->all());
        self::assertSame([$this->tag->id], $loaded->tags->pluck('id')->all());

        $this->repository->save($loaded, [$this->otherCategory->id], []);

        $updated = $this->repository->findByIdWithRelations($article->id);

        self::assertNotNull($updated);
        self::assertSame([$this->otherCategory->id], $updated->categories->pluck('id')->all());
        self::assertSame([], $updated->tags->pluck('id')->all());
    }

    private function article(string $slug, ArticleStatus $status, ?Carbon $publishedAt): Article
    {
        return Article::query()->create([
            'author_id' => $this->user->id,
            'title' => 'Статья ' . $slug,
            'slug' => $slug,
            'content' => 'Текст',
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }
}
