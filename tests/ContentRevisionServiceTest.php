<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\ContentRevision;
use App\Models\Page;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\ContentRevisionRepository;
use App\Repositories\PageRepository;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class ContentRevisionServiceTest extends TestCase
{
    private string $projectDir;
    private ContentRevisionService $service;
    private User $user;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-revision-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/public/images/posts', 0o775, true);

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

        $this->user = User::query()->create([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $this->service = new ContentRevisionService(
            new ContentRevisionRepository(),
            new ArticleRepository(),
            new BookRepository(),
            new BookChapterRepository(),
            new PageRepository(),
            new ContentSanitizer(),
            $this->projectDir,
        );
    }

    protected function tearDown(): void
    {
        if (is_dir($this->projectDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->projectDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $entry) {
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }

            @rmdir($this->projectDir);
        }
    }

    public function testRecordsArticleSnapshotsAndSkipsUnchangedFields(): void
    {
        $article = $this->makeArticle('first', 'Первая версия', '<p>Текст 1</p>');

        $first = $this->service->record(ContentRevisionService::TYPE_ARTICLE, $article);
        self::assertNotNull($first);
        self::assertSame(1, $first->revision_number);
        self::assertSame('Первая версия', $first->snapshot['title']);
        self::assertSame('first', $first->snapshot['slug']);
        self::assertSame('<p>Текст 1</p>', $first->snapshot['content']);

        self::assertNull($this->service->record(ContentRevisionService::TYPE_ARTICLE, $article));

        $article->title = 'Вторая версия';
        $article->content = '<p>Текст 2</p>';
        $article->save();

        $second = $this->service->record(ContentRevisionService::TYPE_ARTICLE, $article);
        self::assertNotNull($second);
        self::assertSame(2, $second->revision_number);
        self::assertSame('Вторая версия', $second->snapshot['title']);
        self::assertSame('<p>Текст 2</p>', $second->snapshot['content']);

        $revisions = $this->service->revisions(ContentRevisionService::TYPE_ARTICLE, (int) $article->id);
        self::assertSame([2, 1], $revisions->pluck('revision_number')->all());
        self::assertSame(2, (new ContentRevisionRepository())->countFor(
            ContentRevisionService::TYPE_ARTICLE,
            (int) $article->id
        ));
        self::assertNotNull($this->service->findRevision(
            ContentRevisionService::TYPE_ARTICLE,
            (int) $article->id,
            (int) $first->id
        ));
        self::assertNull($this->service->findRevision(
            ContentRevisionService::TYPE_ARTICLE,
            (int) $article->id,
            (int) $second->id + 100
        ));
    }

    public function testRestoreCreatesNewVersionAndRequiresExistingCover(): void
    {
        file_put_contents($this->projectDir . '/public/images/posts/old.jpg', 'old');
        file_put_contents($this->projectDir . '/public/images/posts/new.jpg', 'new');

        $article = $this->makeArticle('cover-story', 'Старая версия', '<p>Старый текст</p>');
        $article->cover_path = 'images/posts/old.jpg';
        $article->save();

        $first = $this->service->record(ContentRevisionService::TYPE_ARTICLE, $article);
        self::assertNotNull($first);

        $article->title = 'Новая версия';
        $article->content = '<p>Новый текст</p>';
        $article->cover_path = 'images/posts/new.jpg';
        $article->save();
        $this->service->record(ContentRevisionService::TYPE_ARTICLE, $article);

        unlink($this->projectDir . '/public/images/posts/old.jpg');

        $missingCover = $this->service->restore(
            ContentRevisionService::TYPE_ARTICLE,
            (int) $article->id,
            (int) $first->id
        );
        self::assertNotNull($missingCover);
        self::assertTrue($missingCover['cover_missing']);
        self::assertSame(3, $missingCover['revision']?->revision_number);

        $restored = Article::query()->find($article->id);
        self::assertSame('Старая версия', $restored?->title);
        self::assertSame('<p>Старый текст</p>', $restored?->content);
        self::assertSame('images/posts/new.jpg', $restored?->cover_path);

        file_put_contents($this->projectDir . '/public/images/posts/old.jpg', 'old');
        $restoredCover = $this->service->restore(
            ContentRevisionService::TYPE_ARTICLE,
            (int) $article->id,
            (int) $first->id
        );

        self::assertNotNull($restoredCover);
        self::assertFalse($restoredCover['cover_missing']);
        self::assertSame(4, $restoredCover['revision']?->revision_number);
        self::assertSame('images/posts/old.jpg', Article::query()->find($article->id)?->cover_path);
        self::assertSame(
            4,
            (new ContentRevisionRepository())->countFor(ContentRevisionService::TYPE_ARTICLE, (int) $article->id)
        );
    }

    public function testRestoresWithConflictingSlugAndSupportsBookChapterAndPage(): void
    {
        $article = $this->makeArticle('conflict', 'Статья', '<p>Текст</p>');
        $first = $this->service->record(ContentRevisionService::TYPE_ARTICLE, $article);
        self::assertNotNull($first);

        $article->slug = 'changed';
        $article->save();
        $this->service->record(ContentRevisionService::TYPE_ARTICLE, $article);

        $this->makeArticle('conflict', 'Другая статья', '<p>Другой текст</p>');

        $restored = $this->service->restore(
            ContentRevisionService::TYPE_ARTICLE,
            (int) $article->id,
            (int) $first->id
        );
        self::assertNotNull($restored);
        self::assertFalse($restored['cover_missing']);
        self::assertSame('conflict-2', Article::query()->find($article->id)?->slug);

        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->user->id,
            'title' => 'Книга',
            'slug' => 'book-one',
            'subtitle' => 'Подзаголовок',
            'annotation' => 'Аннотация',
            'status' => BookStatus::Draft,
            'sort_order' => 1,
            'meta_description' => 'Meta',
        ]);
        $bookFirst = $this->service->record(ContentRevisionService::TYPE_BOOK, $book);
        self::assertNotNull($bookFirst);

        $book->title = 'Книга 2';
        $book->subtitle = 'Другой';
        $book->annotation = 'Другая аннотация';
        $book->meta_description = null;
        $book->save();
        $this->service->record(ContentRevisionService::TYPE_BOOK, $book);

        $bookRestore = $this->service->restore(
            ContentRevisionService::TYPE_BOOK,
            (int) $book->id,
            (int) $bookFirst->id
        );
        self::assertNotNull($bookRestore);
        self::assertSame(3, $bookRestore['revision']?->revision_number);
        $restoredBook = Book::query()->find($book->id);
        self::assertSame('Книга', $restoredBook?->title);
        self::assertSame('Подзаголовок', $restoredBook?->subtitle);
        self::assertSame('Аннотация', $restoredBook?->annotation);
        self::assertSame('Meta', $restoredBook?->meta_description);

        $chapter = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Глава',
            'slug' => 'chapter-one',
            'content' => '<p>Глава 1</p>',
            'sort_order' => 1,
        ]);
        $chapterFirst = $this->service->record(ContentRevisionService::TYPE_CHAPTER, $chapter);
        self::assertNotNull($chapterFirst);

        $chapter->content = '<p>Глава 2</p>';
        $chapter->save();
        $this->service->record(ContentRevisionService::TYPE_CHAPTER, $chapter);

        $chapterRestore = $this->service->restore(
            ContentRevisionService::TYPE_CHAPTER,
            (int) $chapter->id,
            (int) $chapterFirst->id
        );
        self::assertNotNull($chapterRestore);
        self::assertSame('<p>Глава 1</p>', BookChapter::query()->find($chapter->id)?->content);

        $page = Page::query()->create([
            'title' => 'О нас',
            'slug' => 'about',
            'content' => '<p>Страница 1</p>',
            'meta_description' => 'Описание',
            'show_in_footer' => true,
            'sort_order' => 1,
        ]);
        $pageFirst = $this->service->record(ContentRevisionService::TYPE_PAGE, $page);
        self::assertNotNull($pageFirst);

        $page->title = 'О компании';
        $page->content = '<p>Страница 2</p>';
        $page->meta_description = null;
        $page->save();
        $this->service->record(ContentRevisionService::TYPE_PAGE, $page);

        $pageRestore = $this->service->restore(
            ContentRevisionService::TYPE_PAGE,
            (int) $page->id,
            (int) $pageFirst->id
        );
        self::assertNotNull($pageRestore);
        $restoredPage = Page::query()->find($page->id);
        self::assertSame('О нас', $restoredPage?->title);
        self::assertSame('<p>Страница 1</p>', $restoredPage?->content);
        self::assertSame('Описание', $restoredPage?->meta_description);

        $this->service->deleteForBook($book);
        self::assertSame(0, ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_BOOK)
            ->where('revisionable_id', $book->id)
            ->count());
        self::assertSame(0, ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_CHAPTER)
            ->where('revisionable_id', $chapter->id)
            ->count());
    }

    private function makeArticle(string $slug, string $title, string $content): Article
    {
        return Article::query()->create([
            'author_id' => $this->user->id,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => 'Кратко',
            'content' => $content,
            'status' => ArticleStatus::Draft,
        ]);
    }
}
