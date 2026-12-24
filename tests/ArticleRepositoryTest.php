<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Filters\ArticleListFilter;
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

    public function testRelatedPostsUseSameCategoryAndSkipUnavailableArticles(): void
    {
        $current = $this->article('current', ArticleStatus::Published, Carbon::now()->subDays(5));
        $current->categories()->attach($this->category->id);

        $older = $this->article('older-related', ArticleStatus::Published, Carbon::now()->subDays(3));
        $older->categories()->attach($this->category->id);

        $newer = $this->article('newer-related', ArticleStatus::Published, Carbon::now()->subDay());
        $newer->categories()->attach($this->category->id);

        $other = $this->article('other-related', ArticleStatus::Published, Carbon::now());
        $other->categories()->attach($this->otherCategory->id);

        $draft = $this->article('draft-related', ArticleStatus::Draft, null);
        $draft->categories()->attach($this->category->id);

        $future = $this->article('future-related', ArticleStatus::Published, Carbon::now()->addDay());
        $future->categories()->attach($this->category->id);

        $related = $this->repository->findRelatedPublished((int) $current->id, [$this->category->id], 3);

        self::assertSame([$newer->id, $older->id], $related->pluck('id')->all());
    }

    public function testRelatedPostsFallBackToLatestAndRespectLimit(): void
    {
        $current = $this->article('current', ArticleStatus::Published, Carbon::now());
        $first = $this->article('first', ArticleStatus::Published, Carbon::now()->subDay());
        $second = $this->article('second', ArticleStatus::Published, Carbon::now()->subDays(2));
        $this->article('third', ArticleStatus::Published, Carbon::now()->subDays(3));

        $related = $this->repository->findRelatedPublished((int) $current->id, [], 2);

        self::assertSame([$first->id, $second->id], $related->pluck('id')->all());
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

    public function testMediaPathUsageIsCountedExactly(): void
    {
        $cover = $this->article('cover', ArticleStatus::Draft, null);
        $cover->cover_path = 'images/posts/hero/cover.jpg';
        $cover->save();

        $content = $this->article('content', ArticleStatus::Draft, null);
        $content->content = '<img src="/uploads/editor/hero/a.jpg">';
        $content->save();

        $similar = $this->article('similar', ArticleStatus::Draft, null);
        $similar->content = '<img src="/uploads/editor/hero/A.JPG">';
        $similar->save();

        self::assertSame(1, $this->repository->countByMediaPath('images/posts/hero/cover.jpg', true));
        self::assertSame(0, $this->repository->countByMediaPath('images/posts/hero/cover.jpg', false));
        self::assertSame(1, $this->repository->countByMediaPath('uploads/editor/hero/a.jpg', false));
        self::assertSame(1, $this->repository->countByMediaPath('uploads/editor/hero/a.jpg', true));
    }

    public function testMediaPrefixIsRewrittenInCoverAndContent(): void
    {
        $article = $this->article('rewrite', ArticleStatus::Draft, null);
        $article->cover_path = 'images/posts/old/cover.jpg';
        $article->content = '<img src="/uploads/editor/old/a.jpg"> <img src="/uploads/editor/older/b.jpg">';
        $article->save();

        self::assertSame(
            1,
            $this->repository->rewriteMediaPrefix('images/posts/old/', 'images/posts/new/', true)
        );
        self::assertSame(
            1,
            $this->repository->rewriteMediaPrefix('uploads/editor/old/', 'uploads/editor/new/', false)
        );

        $reloaded = $this->repository->findById($article->id);
        self::assertNotNull($reloaded);
        self::assertSame('images/posts/new/cover.jpg', $reloaded->cover_path);
        self::assertSame(
            '<img src="/uploads/editor/new/a.jpg"> <img src="/uploads/editor/older/b.jpg">',
            $reloaded->content
        );
    }

    public function testMediaFileUsageMapCountsDistinctArticles(): void
    {
        $cover = $this->article('cover-map', ArticleStatus::Draft, null);
        $cover->cover_path = 'images/posts/hero/cover.jpg';
        $cover->save();

        $content = $this->article('content-map', ArticleStatus::Draft, null);
        $content->content = '<img src="/uploads/editor/hero/a.jpg">';
        $content->save();

        $both = $this->article('both-map', ArticleStatus::Draft, null);
        $both->cover_path = 'images/posts/hero/cover.jpg';
        $both->content = '<img src="/uploads/editor/hero/a.jpg">';
        $both->save();

        $map = $this->repository->countUsageMap(
            ['images/posts/hero/cover.jpg', 'uploads/editor/hero/a.jpg'],
            true
        );

        self::assertSame(2, $map['images/posts/hero/cover.jpg']);
        self::assertSame(2, $map['uploads/editor/hero/a.jpg']);
        self::assertSame([], $this->repository->countUsageMap([], true));
    }

    public function testMediaFileReplacementRespectsPathBoundaries(): void
    {
        $article = $this->article('replace-file', ArticleStatus::Draft, null);
        $article->cover_path = 'images/posts/hero/cover.jpg';
        $article->content = '<img src="uploads/editor/hero/a.jpg"> <img src="uploads/editor/hero/a.jpg2">';
        $article->save();

        $other = $this->article('replace-other', ArticleStatus::Draft, null);
        $other->cover_path = 'images/posts/hero/cover.jpg2';
        $other->save();

        self::assertSame(
            1,
            $this->repository->replaceMediaFile(
                'images/posts/hero/cover.jpg',
                'images/posts/hero/new-cover.jpg',
                true
            )
        );
        self::assertSame(
            1,
            $this->repository->replaceMediaFile(
                'uploads/editor/hero/a.jpg',
                'uploads/editor/hero/b.jpg',
                false
            )
        );

        $reloaded = $this->repository->findById($article->id);
        self::assertNotNull($reloaded);
        self::assertSame('images/posts/hero/new-cover.jpg', $reloaded->cover_path);
        self::assertSame(
            '<img src="uploads/editor/hero/b.jpg"> <img src="uploads/editor/hero/a.jpg2">',
            $reloaded->content
        );

        $otherReloaded = $this->repository->findById($other->id);
        self::assertNotNull($otherReloaded);
        self::assertSame('images/posts/hero/cover.jpg2', $otherReloaded->cover_path);
    }

    public function testSearchMatchesTitleExcerptAndContentOnlyForPublished(): void
    {
        $titleMatch = $this->article('title-only', ArticleStatus::Published, Carbon::now()->subDays(3));
        $titleMatch->title = 'Search basics';
        $titleMatch->save();

        $excerptMatch = $this->article('excerpt-only', ArticleStatus::Published, Carbon::now()->subDay());
        $excerptMatch->title = 'Other article';
        $excerptMatch->excerpt = 'How to search quickly';
        $excerptMatch->save();

        $contentMatch = $this->article('content-only', ArticleStatus::Published, Carbon::now()->subDays(2));
        $contentMatch->title = 'Third article';
        $contentMatch->content = '<p>Full search inside the text</p>';
        $contentMatch->save();

        $draft = $this->article('search-draft', ArticleStatus::Draft, null);
        $draft->title = 'Search draft';
        $draft->save();

        $future = $this->article('search-future', ArticleStatus::Published, Carbon::now()->addDay());
        $future->title = 'Search future';
        $future->save();

        $page = $this->repository->paginatePublishedBySearch('search');

        self::assertSame(3, $page->total);
        self::assertSame(
            [$titleMatch->id, $excerptMatch->id, $contentMatch->id],
            $page->items->pluck('id')->all()
        );
    }

    public function testSearchIgnoresLikeWildcardsAndRequiresText(): void
    {
        $article = $this->article('wildcard', ArticleStatus::Published, Carbon::now()->subDay());
        $article->title = 'Search wildcard';
        $article->save();

        foreach (['%', '_', '\\', '   ', ''] as $term) {
            self::assertSame(0, $this->repository->paginatePublishedBySearch($term)->total, $term);
        }
    }

    public function testSearchPaginatesResults(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $article = $this->article('paged-' . $i, ArticleStatus::Published, Carbon::now()->subDays($i));
            $article->title = 'Search page ' . $i;
            $article->save();
        }

        $first = $this->repository->paginatePublishedBySearch('search', 1, 2);
        $second = $this->repository->paginatePublishedBySearch('search', 2, 2);

        self::assertSame(3, $first->total);
        self::assertSame(2, $first->lastPage());
        self::assertCount(2, $first->items);
        self::assertCount(1, $second->items);
    }

    public function testAdjacentPublishedArticlesSkipDraftsArchivedAndFuture(): void
    {
        $older = $this->article('older', ArticleStatus::Published, Carbon::now()->subDays(3));
        $current = $this->article('current', ArticleStatus::Published, Carbon::now()->subDays(2));
        $newer = $this->article('newer', ArticleStatus::Published, Carbon::now()->subDay());

        $this->article('draft-neighbour', ArticleStatus::Draft, Carbon::now()->subHours(6));
        $this->article('archived-neighbour', ArticleStatus::Archived, Carbon::now()->subHours(5));
        $this->article('future-neighbour', ArticleStatus::Published, Carbon::now()->addDay());

        self::assertSame($older->id, $this->repository->findPreviousPublished($current)?->id);
        self::assertSame($newer->id, $this->repository->findNextPublished($current)?->id);
        self::assertNull($this->repository->findPreviousPublished($older));
        self::assertNull($this->repository->findNextPublished($newer));
    }

    public function testAdjacentArticlesUseIdWhenPublishedAtIsEqual(): void
    {
        $publishedAt = Carbon::now()->subDay()->startOfMinute();
        $first = $this->article('same-time-1', ArticleStatus::Published, $publishedAt);
        $second = $this->article('same-time-2', ArticleStatus::Published, $publishedAt);
        $third = $this->article('same-time-3', ArticleStatus::Published, $publishedAt);

        self::assertSame($third->id, $this->repository->findNextPublished($second)?->id);
        self::assertSame($first->id, $this->repository->findPreviousPublished($second)?->id);
        self::assertNull($this->repository->findNextPublished($third));
        self::assertNull($this->repository->findPreviousPublished($first));
    }

    public function testAdjacentArticlesTreatMissingPublishedAtAsOldest(): void
    {
        $dated = $this->article('dated', ArticleStatus::Published, Carbon::now()->subDay());
        $nullOlder = $this->article('null-older', ArticleStatus::Published, null);
        $nullNewer = $this->article('null-newer', ArticleStatus::Published, null);

        self::assertSame($nullNewer->id, $this->repository->findPreviousPublished($dated)?->id);
        self::assertSame($dated->id, $this->repository->findNextPublished($nullNewer)?->id);
        self::assertSame($nullOlder->id, $this->repository->findPreviousPublished($nullNewer)?->id);
        self::assertSame($nullNewer->id, $this->repository->findNextPublished($nullOlder)?->id);
        self::assertNull($this->repository->findPreviousPublished($nullOlder));
    }

    public function testAdminPaginationSeparatesScheduledFromPublished(): void
    {
        $live = $this->article('live', ArticleStatus::Published, Carbon::now()->subDay());
        $scheduled = $this->article('scheduled', ArticleStatus::Published, Carbon::now()->addDay());
        $this->article('draft-admin', ArticleStatus::Draft, null);

        $publishedPage = $this->repository->paginateForAdmin(ArticleListFilter::fromQuery(['status' => 'published']));

        self::assertSame([$live->id], $publishedPage->items->pluck('id')->all());
        self::assertSame(1, $publishedPage->total);

        $scheduledPage = $this->repository->paginateForAdmin(ArticleListFilter::fromQuery(['status' => 'scheduled']));

        self::assertSame([$scheduled->id], $scheduledPage->items->pluck('id')->all());
        self::assertSame(1, $scheduledPage->total);
        self::assertTrue($scheduledPage->items->first()?->isScheduled());
        self::assertFalse($scheduledPage->items->first()?->isLive());
        self::assertTrue($live->isLive());
    }

    public function testTrashPaginationSlugChecksRestoreAndForceDelete(): void
    {
        $active = $this->article('active-trash-test', ArticleStatus::Published, Carbon::now()->subDay());
        $trashed = $this->article('trashed-trash-test', ArticleStatus::Draft, null);

        $this->repository->delete($trashed);

        self::assertNull($this->repository->findById((int) $trashed->id));
        self::assertNotNull($this->repository->findByIdWithRelations((int) $trashed->id, true));
        self::assertSame(1, $this->repository->countAll());
        self::assertTrue($this->repository->slugExists('trashed-trash-test'));
        self::assertFalse($this->repository->slugExists('trashed-trash-test', (int) $trashed->id));

        $trashPage = $this->repository->paginateForAdmin(ArticleListFilter::fromQuery(['trashed' => '1']));

        self::assertSame([$trashed->id], $trashPage->items->pluck('id')->all());
        self::assertSame(1, $trashPage->total);

        $activePage = $this->repository->paginateForAdmin(ArticleListFilter::fromQuery([]));

        self::assertSame([$active->id], $activePage->items->pluck('id')->all());

        $this->repository->restore($trashed);
        self::assertNotNull($this->repository->findById((int) $trashed->id));

        $this->repository->delete($trashed);
        $this->repository->forceDelete($trashed);
        self::assertNull(Article::withTrashed()->find($trashed->id));
    }

    public function testAdminFilterAppliesRelationsDatesAndSafeSorting(): void
    {
        $secondUser = User::query()->create([
            'name' => 'Второй автор',
            'email' => 'second@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $secondTag = Tag::query()->create(['name' => 'Frontend', 'slug' => 'frontend']);

        $matching = $this->article('matching', ArticleStatus::Published, Carbon::now()->subDays(2));
        $matching->categories()->attach($this->category->id);
        $matching->tags()->attach($this->tag->id);
        $matching->created_at = Carbon::now()->subDays(2);
        $matching->save();

        $newer = $this->article('newer-title', ArticleStatus::Published, Carbon::now()->subDay());
        $newer->categories()->attach($this->otherCategory->id);
        $newer->tags()->attach($this->tag->id);
        $newer->author_id = $secondUser->id;
        $newer->save();

        $otherTag = $this->article('other-tag', ArticleStatus::Published, Carbon::now()->subDay());
        $otherTag->categories()->attach($this->category->id);
        $otherTag->tags()->attach($secondTag->id);

        $old = $this->article('too-old', ArticleStatus::Published, Carbon::now()->subDays(10));
        $old->categories()->attach($this->category->id);
        $old->tags()->attach($this->tag->id);

        $filter = ArticleListFilter::fromQuery([
            'tag' => (string) $this->tag->id,
            'author' => (string) $this->user->id,
            'date_from' => Carbon::now()->subDays(3)->format('Y-m-d'),
            'date_to' => Carbon::now()->subDay()->format('Y-m-d'),
            'sort' => 'title',
            'dir' => 'asc',
            'per_page' => '10',
            'page' => '2',
        ]);
        $page = $this->repository->paginateForAdmin($filter);

        self::assertSame(1, $page->total);
        self::assertSame([$matching->id], $page->items->pluck('id')->all());
        self::assertSame(1, $page->currentPage);

        $sorted = $this->repository->paginateForAdmin(ArticleListFilter::fromQuery([
            'sort' => 'title',
            'dir' => 'asc',
            'per_page' => '10',
            'page' => '1',
        ]));
        self::assertCount(4, $sorted->items);
        self::assertSame('matching', $sorted->items->first()?->slug);

        self::assertSame([
            'tag' => (int) $this->tag->id,
            'author' => (int) $this->user->id,
            'date_from' => Carbon::now()->subDays(3)->format('Y-m-d'),
            'date_to' => Carbon::now()->subDay()->format('Y-m-d'),
            'sort' => 'title',
            'dir' => 'asc',
            'per_page' => 10,
            'page' => 2,
        ], $filter->toQuery(true));

        $sanitized = ArticleListFilter::fromQuery([
            'status' => 'unknown',
            'sort' => 'password_hash',
            'dir' => 'sideways',
            'per_page' => '999',
            'page' => '-5',
            'date_from' => 'not-a-date',
        ]);
        self::assertNull($sanitized->status);
        self::assertSame('created_at', $sanitized->sort);
        self::assertSame('desc', $sanitized->dir);
        self::assertSame(20, $sanitized->perPage);
        self::assertSame(1, $sanitized->page);
        self::assertNull($sanitized->dateFrom);
        self::assertSame([], $sanitized->toQuery());
    }

    public function testDashboardQueriesFilterByAuthorAndCountAttention(): void
    {
        $otherUser = User::query()->create([
            'name' => 'Другой автор',
            'email' => 'other@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $ownPublished = $this->article('own-published', ArticleStatus::Published, Carbon::now()->subDay());
        $otherPublished = $this->article('other-published', ArticleStatus::Published, Carbon::now()->subDay());
        $otherPublished->author_id = $otherUser->id;
        $otherPublished->save();
        $ownScheduled = $this->article('own-scheduled', ArticleStatus::Published, Carbon::now()->addDay());
        $ownScheduled->author_id = $this->user->id;
        $ownScheduled->save();
        $otherScheduled = $this->article('other-scheduled', ArticleStatus::Published, Carbon::now()->addDay());
        $otherScheduled->author_id = $otherUser->id;
        $otherScheduled->save();
        $ownDraft = $this->article('own-draft', ArticleStatus::Draft, null);
        $ownDraft->author_id = $this->user->id;
        $ownDraft->save();
        Article::query()->whereKey($ownDraft->id)->update([
            'updated_at' => Carbon::now()->subDays(20),
        ]);
        $otherDraft = $this->article('other-draft', ArticleStatus::Draft, null);
        $otherDraft->author_id = $otherUser->id;
        $otherDraft->save();

        Article::query()->whereKey($ownPublished->id)->update([
            'excerpt' => 'Описание',
            'cover_path' => 'images/posts/cover.jpg',
        ]);
        $ownPublished->tags()->attach($this->tag->id);
        $ownPublished->categories()->attach($this->category->id);

        self::assertSame(6, $this->repository->countAll());
        self::assertSame(3, $this->repository->countAll((int) $this->user->id));
        self::assertSame(2, $this->repository->countPublished());
        self::assertSame(1, $this->repository->countPublished((int) $this->user->id));
        self::assertSame(1, $this->repository->countByStatus(ArticleStatus::Draft, (int) $this->user->id));
        self::assertSame([$ownScheduled->id], $this->repository->findScheduledForAdmin(5, (int) $this->user->id)->pluck('id')->all());
        self::assertSame([$ownDraft->id], $this->repository->findLatestDrafts(5, (int) $this->user->id)->pluck('id')->all());
        self::assertSame(3, $this->repository->findLatestForAdmin(5, (int) $this->user->id)->count());

        $dayCounts = array_column($this->repository->publicationCountsByDay(3, (int) $this->user->id), 'count');
        self::assertSame(3, array_sum($dayCounts));

        self::assertSame(1, $this->repository->countStaleDrafts(14, (int) $this->user->id));
        self::assertSame(1, $this->repository->countPublishedWithoutCategory((int) $this->user->id));
        self::assertSame(1, $this->repository->countPublishedWithoutCover((int) $this->user->id));
        self::assertSame(3, $this->repository->countPublishedWithoutCover());
        self::assertSame(1, $this->repository->countPublishedWithoutExcerpt((int) $this->user->id));

        $overdue = $this->article('own-overdue', ArticleStatus::Draft, Carbon::now()->subDay());
        $overdue->author_id = $this->user->id;
        $overdue->save();
        self::assertSame(1, $this->repository->countOverdueScheduled((int) $this->user->id));
        self::assertSame(0, $this->repository->countOverdueScheduled((int) $otherUser->id));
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
