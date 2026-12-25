<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Filters\BookListFilter;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\User;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class BookRepositoryTest extends TestCase
{
    private BookRepository $books;
    private BookChapterRepository $chapters;
    private int $userId;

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

        $user = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->userId = (int) $user->id;

        $this->books = new BookRepository();
        $this->chapters = new BookChapterRepository();
    }

    public function testPublishedScopeFiltersStatusDateAndSoftDeleted(): void
    {
        $live = $this->book('live', BookStatus::Published, Carbon::now()->subDay());
        $noDate = $this->book('no-date', BookStatus::Published, null);
        $future = $this->book('future', BookStatus::Published, Carbon::now()->addDay());
        $this->book('draft', BookStatus::Draft, Carbon::now()->subDay());
        $this->book('archived', BookStatus::Archived, Carbon::now()->subDay());
        $deleted = $this->book('deleted', BookStatus::Published, Carbon::now()->subDay());
        $deleted->delete();

        $ids = Book::published()->orderBy('id')->pluck('id')->all();

        self::assertSame([$live->id, $noDate->id], $ids);
        self::assertSame($live->id, $this->books->findPublishedBySlug('live')?->id);
        self::assertNull($this->books->findPublishedBySlug('future'));
        self::assertNull($this->books->findPublishedBySlug('draft'));
        self::assertNull($this->books->findPublishedBySlug('archived'));
        self::assertNull($this->books->findPublishedBySlug('deleted'));
    }

    public function testPaginatePublishedFiltersByTypeAndSortsByDate(): void
    {
        $older = $this->book('older', BookStatus::Published, Carbon::now()->subDays(3), BookType::Book);
        $newer = $this->book('newer', BookStatus::Published, Carbon::now()->subDay(), BookType::Textbook);
        $this->book('draft', BookStatus::Draft, Carbon::now()->subHour(), BookType::Book);

        $this->chapter($older->id, 'one', 1);

        $page = $this->books->paginatePublished(1, 9);
        self::assertSame(2, $page->total);
        self::assertSame([$newer->id, $older->id], $page->items->pluck('id')->all());
        self::assertSame(1, (int) $page->items->firstWhere('id', $older->id)?->chapters_count);

        $textbooks = $this->books->paginatePublished(1, 9, BookType::Textbook);
        self::assertSame(1, $textbooks->total);
        self::assertSame($newer->id, $textbooks->items->first()?->id);

        $paged = $this->books->paginatePublished(2, 1);
        self::assertSame(2, $paged->total);
        self::assertSame($older->id, $paged->items->first()?->id);
    }

    public function testAdminPaginationFiltersAndTrash(): void
    {
        $draft = $this->book('draft-one', BookStatus::Draft, null, BookType::Book);
        $draft->title = 'Searchable draft';
        $draft->save();

        $published = $this->book('published-one', BookStatus::Published, Carbon::now()->subDay(), BookType::Textbook);
        $trashed = $this->book('trashed-one', BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($trashed->id, 'chapter', 1);
        $this->books->delete($trashed);

        self::assertSame(1, $this->books->paginateForAdmin(BookListFilter::fromQuery(['q' => 'Searchable']))->total);
        self::assertSame($published->id, $this->books->paginateForAdmin(BookListFilter::fromQuery(['type' => 'textbook']))->items->first()?->id);
        self::assertSame($draft->id, $this->books->paginateForAdmin(BookListFilter::fromQuery(['status' => 'draft']))->items->first()?->id);

        $trashPage = $this->books->paginateForAdmin(BookListFilter::fromQuery(['trashed' => '1']));
        self::assertSame(1, $trashPage->total);
        self::assertSame($trashed->id, $trashPage->items->first()?->id);
        self::assertSame(1, (int) $trashPage->items->first()?->chapters_count);
    }

    public function testSitemapAndFeedOnlyIncludePublishedBooksAndChapters(): void
    {
        $live = $this->book('live', BookStatus::Published, Carbon::now()->subDay());
        $liveChapter = $this->chapter($live->id, 'intro', 1);
        $future = $this->book('future', BookStatus::Published, Carbon::now()->addDay());
        $this->chapter($future->id, 'future-chapter', 1);
        $draft = $this->book('draft', BookStatus::Draft, null);
        $this->chapter($draft->id, 'draft-chapter', 1);
        $deleted = $this->book('deleted', BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($deleted->id, 'deleted-chapter', 1);
        $this->books->delete($deleted);

        $sitemapBooks = $this->books->findPublishedForSitemap();
        self::assertSame([$live->id], $sitemapBooks->pluck('id')->all());
        self::assertSame([$liveChapter->id], $sitemapBooks->first()?->chapters->pluck('id')->all());

        self::assertSame([$live->id], $this->books->findPublishedForFeed()->pluck('id')->all());
        self::assertSame([$liveChapter->id], $this->books->findLatestChaptersForFeed()->pluck('id')->all());
    }

    public function testSoftDeleteCascadesToChaptersAndRestoreBringsThemBack(): void
    {
        $book = $this->book('book', BookStatus::Published, Carbon::now()->subDay());
        $first = $this->chapter($book->id, 'first', 1);
        $second = $this->chapter($book->id, 'second', 2);

        $this->books->delete($book);

        self::assertNotNull(Book::withTrashed()->find($book->id)?->deleted_at);
        self::assertSame(0, BookChapter::query()->where('book_id', $book->id)->count());
        self::assertSame(2, BookChapter::withTrashed()->where('book_id', $book->id)->count());
        self::assertNull($this->chapters->findBySlug($book->id, 'first'));

        $trashed = $this->books->findByIdWithTrashed($book->id);
        self::assertNotNull($trashed);
        $this->books->restore($trashed);

        self::assertNull(Book::query()->find($book->id)?->deleted_at);
        self::assertSame(
            [$first->id, $second->id],
            BookChapter::query()->where('book_id', $book->id)->orderBy('id')->pluck('id')->all(),
        );
    }

    public function testForceDeleteRemovesBookAndTrashedChapters(): void
    {
        $book = $this->book('book', BookStatus::Published, Carbon::now()->subDay());
        $chapter = $this->chapter($book->id, 'first', 1);
        $this->books->delete($book);

        $trashed = $this->books->findByIdWithTrashed($book->id);
        self::assertNotNull($trashed);
        $this->books->forceDelete($trashed);

        self::assertNull(Book::withTrashed()->find($book->id));
        self::assertNull(BookChapter::withTrashed()->find($chapter->id));
    }

    public function testSlugExistsIgnoresSelfAndTrashedBooks(): void
    {
        $book = $this->book('slug', BookStatus::Draft, null);
        $this->assertTrue($this->books->slugExists('slug'));
        $this->assertFalse($this->books->slugExists('slug', $book->id));
        $this->assertFalse($this->books->slugExists('other'));

        $this->books->delete($book);
        $this->assertFalse($this->books->slugExists('slug'));
    }

    public function testChapterOrderingNavigationAndSlugChecks(): void
    {
        $book = $this->book('book', BookStatus::Published, Carbon::now()->subDay());
        $other = $this->book('other', BookStatus::Published, Carbon::now()->subDay());

        $first = $this->chapter($book->id, 'first', 1);
        $secondA = $this->chapter($book->id, 'second-a', 2);
        $secondB = $this->chapter($book->id, 'second-b', 2);
        $third = $this->chapter($book->id, 'third', 3);
        $this->chapter($other->id, 'first', 1);

        self::assertSame(
            [$first->id, $secondA->id, $secondB->id, $third->id],
            $this->chapters->findAllByBook($book->id)->pluck('id')->all(),
        );
        self::assertSame($secondA->id, $this->chapters->findPrevious($secondB)?->id);
        self::assertSame($secondB->id, $this->chapters->findNext($secondA)?->id);
        self::assertNull($this->chapters->findPrevious($first));
        self::assertNull($this->chapters->findNext($third));
        self::assertSame(4, $this->chapters->countActiveByBook($book->id));
        self::assertSame(3, $this->chapters->maxSortOrder($book->id));
        self::assertTrue($this->chapters->slugExists($book->id, 'first'));
        self::assertFalse($this->chapters->slugExists($book->id, 'first', $first->id));
        self::assertTrue($this->chapters->slugExists($other->id, 'first'));

        $trashed = BookChapter::withTrashed()->find($secondB->id);
        self::assertNotNull($trashed);
        $this->chapters->delete($trashed);
        self::assertSame($third->id, $this->chapters->findNext($secondA)?->id);
        self::assertFalse($this->chapters->slugExists($book->id, 'second-b'));

        $this->chapters->restore($trashed);
        self::assertNotNull(BookChapter::query()->find($secondB->id));
    }

    public function testMediaReferencesIncludeBooksAndTrashedChapters(): void
    {
        $cover = 'images/posts/books/abc.jpg';
        $inline = 'uploads/editor/story.png';

        $book = $this->book('book', BookStatus::Published, Carbon::now()->subDay());
        $book->cover_path = $cover;
        $book->save();

        $chapter = $this->chapter($book->id, 'chapter', 1);
        $chapter->content = '<p><img src="' . $inline . '"></p>';
        $chapter->save();

        $trashedChapter = $this->chapter($book->id, 'trashed', 2);
        $trashedChapter->content = '<p><img src="' . $inline . '"></p>';
        $trashedChapter->save();
        $trashedChapter->delete();

        $trashedBook = $this->book('trash', BookStatus::Draft, null);
        $trashedBook->cover_path = $cover;
        $trashedBook->save();
        $this->books->delete($trashedBook);

        self::assertSame(2, $this->books->countByCoverPath($cover));
        self::assertSame(2, $this->books->countByMediaPath($cover, true));
        self::assertSame(0, $this->books->countByMediaPath($cover, false));
        self::assertSame(2, $this->books->countByMediaPath($inline, false));
        self::assertSame(
            [$cover => 2, $inline => 2],
            $this->books->countUsageMap([$cover, $inline], true),
        );

        self::assertSame(2, $this->books->replaceMediaFile($inline, 'uploads/editor/moved.png', false));
        self::assertStringContainsString('uploads/editor/moved.png', (string) BookChapter::withTrashed()->find($trashedChapter->id)?->content);

        self::assertSame(2, $this->books->rewriteMediaPrefix('images/posts/books', 'images/posts/new-books', true));
        self::assertSame('images/posts/new-books/abc.jpg', Book::withTrashed()->find($book->id)?->cover_path);
        self::assertSame('images/posts/new-books/abc.jpg', Book::withTrashed()->find($trashedBook->id)?->cover_path);
    }

    public function testCountersExcludeTrashAndCountActiveChapters(): void
    {
        $live = $this->book('live', BookStatus::Published, Carbon::now()->subDay());
        $scheduled = $this->book('scheduled', BookStatus::Published, Carbon::now()->addDay());
        $draft = $this->book('draft', BookStatus::Draft, null);
        $archived = $this->book('archived', BookStatus::Archived, null);
        $trashed = $this->book('trashed', BookStatus::Published, Carbon::now()->subDay());

        $this->chapter($live->id, 'live-1', 1);
        $this->chapter($live->id, 'live-2', 2);
        $this->chapter($scheduled->id, 'scheduled-1', 1);
        $this->chapter($draft->id, 'draft-1', 1);
        $this->chapter($archived->id, 'archived-1', 1);
        $this->chapter($trashed->id, 'trashed-1', 1);

        $this->books->delete($trashed);

        self::assertSame(4, $this->books->countAll());
        self::assertSame(1, $this->books->countPublished());
        self::assertSame(1, $this->books->countByStatus(BookStatus::Draft));
        self::assertSame(1, $this->books->countByStatus(BookStatus::Archived));
        self::assertSame(5, $this->books->countChapters());
    }

    public function testAdminFiltersScheduledBooksDatesAuthorAndSorting(): void
    {
        $otherUser = User::query()->create([
            'name' => 'Другой автор',
            'email' => 'other@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $scheduled = $this->book('scheduled-book', BookStatus::Published, Carbon::now()->addDays(2));
        $scheduled->title = 'Яблочная команда';
        $scheduled->author_id = $otherUser->id;
        $scheduled->save();

        $secondScheduled = $this->book('scheduled-two', BookStatus::Published, Carbon::now()->addDay());
        $secondScheduled->title = 'Апельсиновая книга';
        $secondScheduled->author_id = $otherUser->id;
        $secondScheduled->save();

        $live = $this->book('live-book', BookStatus::Published, Carbon::now()->subDay());
        $live->author_id = $otherUser->id;
        $live->save();

        $draft = $this->book('draft-book', BookStatus::Draft, null);
        $draft->author_id = $otherUser->id;
        $draft->save();

        $scheduledPage = $this->books->paginateForAdmin(BookListFilter::fromQuery([
            'status' => 'scheduled',
            'author' => (string) $otherUser->id,
        ]));
        self::assertSame(2, $scheduledPage->total);
        self::assertSame([$secondScheduled->id, $scheduled->id], $scheduledPage->items->pluck('id')->all());

        $sorted = $this->books->paginateForAdmin(BookListFilter::fromQuery([
            'status' => 'scheduled',
            'sort' => 'title',
            'dir' => 'asc',
        ]));
        self::assertSame([$secondScheduled->id, $scheduled->id], $sorted->items->pluck('id')->all());

        $dateFiltered = $this->books->paginateForAdmin(BookListFilter::fromQuery([
            'date_from' => Carbon::now()->format('Y-m-d'),
            'date_to' => Carbon::now()->addDays(3)->format('Y-m-d'),
            'sort' => 'published_at',
            'dir' => 'desc',
        ]));
        self::assertSame([$scheduled->id, $secondScheduled->id], $dateFiltered->items->pluck('id')->all());

        $filter = BookListFilter::fromQuery([
            'q' => ' книга ',
            'type' => 'textbook',
            'status' => 'published',
            'author' => (string) $otherUser->id,
            'date_from' => '2026-12-10',
            'date_to' => '2026-12-01',
            'trashed' => '1',
            'sort' => 'title',
            'dir' => 'asc',
            'per_page' => '50',
            'page' => '3',
        ]);
        self::assertSame([
            'q' => 'книга',
            'type' => 'textbook',
            'status' => 'published',
            'author' => (int) $otherUser->id,
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-10',
            'trashed' => '1',
            'sort' => 'title',
            'dir' => 'asc',
            'per_page' => 50,
            'page' => 3,
        ], $filter->toQuery(true));

        $scheduledIds = $this->books->findScheduledForAdmin(1)->pluck('id')->all();
        self::assertSame([$secondScheduled->id], $scheduledIds);

        $sanitized = BookListFilter::fromQuery([
            'type' => 'unknown',
            'sort' => 'slug; DROP TABLE books',
            'per_page' => '7',
            'page' => 'abc',
        ]);
        self::assertNull($sanitized->type);
        self::assertSame('created_at', $sanitized->sort);
        self::assertSame(20, $sanitized->perPage);
        self::assertSame(1, $sanitized->page);
    }

    public function testDashboardQueriesFilterByAuthorAndCountAttention(): void
    {
        $owner = User::query()->create([
            'name' => 'Автор',
            'email' => 'owner@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $other = User::query()->create([
            'name' => 'Другой автор',
            'email' => 'other@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $ownPublished = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $owner->id,
            'title' => 'Своя книга',
            'slug' => 'own-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $this->chapter($ownPublished->id, 'own-chapter', 1);

        $ownWithoutChapters = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $owner->id,
            'title' => 'Без глав',
            'slug' => 'own-no-chapters',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $ownScheduled = Book::query()->create([
            'type' => BookType::Textbook,
            'author_id' => $owner->id,
            'title' => 'Запланированная',
            'slug' => 'own-scheduled',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->addDay(),
        ]);
        $this->chapter($ownScheduled->id, 'scheduled-chapter', 1);

        $ownDraft = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $owner->id,
            'title' => 'Черновик',
            'slug' => 'own-draft',
            'status' => BookStatus::Draft,
            'published_at' => null,
        ]);
        Book::query()->whereKey($ownDraft->id)->update([
            'updated_at' => Carbon::now()->subDays(20),
        ]);

        Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $owner->id,
            'title' => 'Просроченная',
            'slug' => 'own-overdue',
            'status' => BookStatus::Draft,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $foreign = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $other->id,
            'title' => 'Чужая книга',
            'slug' => 'foreign-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $this->chapter($foreign->id, 'foreign-chapter', 1);

        self::assertSame(6, $this->books->countAll());
        self::assertSame(5, $this->books->countAll((int) $owner->id));
        self::assertSame(2, $this->books->countPublished((int) $owner->id));
        self::assertSame(2, $this->books->countByStatus(BookStatus::Draft, (int) $owner->id));
        self::assertSame(2, $this->books->countChapters((int) $owner->id));
        self::assertSame([$ownScheduled->id], $this->books->findScheduledForAdmin(5, (int) $owner->id)->pluck('id')->all());
        self::assertSame(1, $this->books->countStaleDrafts(14, (int) $owner->id));
        self::assertSame(1, $this->books->countOverdueScheduled((int) $owner->id));
        self::assertSame(0, $this->books->countOverdueScheduled((int) $other->id));
        self::assertSame(1, $this->books->countPublishedWithoutChapters((int) $owner->id));
        self::assertSame((int) $ownWithoutChapters->id, $ownWithoutChapters->id);
    }

    private function book(string $slug, BookStatus $status, ?Carbon $publishedAt, BookType $type = BookType::Book): Book
    {
        return Book::query()->create([
            'type' => $type,
            'author_id' => $this->userId,
            'title' => 'Книга ' . $slug,
            'slug' => $slug,
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function chapter(int $bookId, string $slug, int $sortOrder): BookChapter
    {
        return BookChapter::query()->create([
            'book_id' => $bookId,
            'title' => 'Глава ' . $slug,
            'slug' => $slug,
            'content' => '<p>Текст</p>',
            'sort_order' => $sortOrder,
        ]);
    }
}
