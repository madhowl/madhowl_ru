<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\BookChapterController;
use App\Controllers\Admin\BookController;
use App\Controllers\Admin\RevisionController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Pagination\PaginationPresenter;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\ContentRevision;
use App\Models\ContentView;
use App\Models\User;
use App\Models\UserRole;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\ContentRevisionRepository;
use App\Repositories\PageRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Repositories\ViewRepository;
use App\Security\RedirectValidator;
use App\Services\AuthService;
use App\Services\BookCoverService;
use App\Services\BookService;
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use App\Services\MediaManagerService;
use App\Services\MediaMetadataService;
use App\Services\MediaReferenceService;
use App\Services\MediaThumbnailService;
use App\Services\MediaTrashService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\UploadedFile;
use League\Route\Http\Exception\ForbiddenException;
use League\Route\Http\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminBookHttpTest extends TestCase
{
    private string $projectDir;
    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private UserRepository $users;
    private int $userId;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-admin-book-' . bin2hex(random_bytes(6));
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-book-throttle-' . bin2hex(random_bytes(6));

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
        $_SESSION = [];

        $this->users = new UserRepository();
        $user = new User([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->users->save($user);
        $this->userId = (int) $user->id;

        $this->session = new Session();
        $this->csrf = new Csrf($this->session);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        $this->removeDirectory($this->throttleDir);
        $_SESSION = [];
    }

    public function testIndexFiltersScheduledBooksAndPreservesQuery(): void
    {
        $scheduled = $this->makeBook('scheduled-filter', 'Будущая книга', BookStatus::Published);
        $scheduled->published_at = Carbon::now()->addDays(2);
        $scheduled->save();

        $live = $this->makeBook('live-filter', 'Живая книга', BookStatus::Published);
        $live->published_at = Carbon::now()->subDay();
        $live->save();

        $this->makeBook('draft-filter', 'Черновая книга', BookStatus::Draft);

        $response = $this->request(
            'GET',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['status' => 'scheduled']
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Будущая книга', $body);
        self::assertStringNotContainsString('Живая книга', $body);
        self::assertStringNotContainsString('Черновая книга', $body);
        self::assertStringContainsString('value="scheduled" selected', $body);
        self::assertStringContainsString('name="author"', $body);
        self::assertStringContainsString('name="date_from"', $body);
        self::assertStringContainsString('name="per_page"', $body);
        self::assertStringContainsString('name="sort"', $body);
        self::assertStringContainsString('<option value="10"', $body);
        self::assertStringContainsString('<option value="20"', $body);
        self::assertStringContainsString('<option value="50"', $body);
        self::assertStringContainsString('aria-label="Выбрать все книги"', $body);
        self::assertStringContainsString('aria-label="Выбрать книгу «', $body);
        self::assertStringContainsString('role="status" aria-live="polite" aria-atomic="true"', $body);

        for ($i = 1; $i <= 10; $i++) {
            $book = $this->makeBook('scheduled-page-' . $i, 'Запланированная книга ' . $i, BookStatus::Published);
            $book->published_at = Carbon::now()->addDays(3 + $i);
            $book->save();
        }

        $paged = $this->request(
            'GET',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: [
                'status' => 'scheduled',
                'sort' => 'title',
                'dir' => 'asc',
                'per_page' => '10',
                'page' => '1',
            ]
        );
        $pagedBody = (string) $paged->getBody();

        self::assertStringContainsString('/admin/books?status=scheduled&amp;sort=title&amp;dir=asc&amp;per_page=10&amp;page=2', $pagedBody);
        self::assertStringContainsString('name="redirect" value="/admin/books?status=scheduled&amp;sort=title&amp;dir=asc&amp;per_page=10"', $pagedBody);
    }

    public function testListsShowViewCounters(): void
    {
        $book = $this->makeBook('views-book', 'Книга с просмотрами', BookStatus::Published);
        $chapter = $this->makeChapter($book->id, 'views-chapter', 'Глава с просмотрами', 1);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Book,
            'viewable_id' => (int) $book->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 1234,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Chapter,
            'viewable_id' => (int) $chapter->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 2345,
        ]);

        $books = $this->request(
            'GET',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
        );
        $booksBody = (string) $books->getBody();

        self::assertSame(200, $books->getStatusCode());
        self::assertStringContainsString('Просмотры', $booksBody);
        self::assertStringContainsString('1 234', $booksBody);

        $chapters = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['bookId' => (string) $book->id]),
        );
        $chaptersBody = (string) $chapters->getBody();

        self::assertSame(200, $chapters->getStatusCode());
        self::assertStringContainsString('Просмотры', $chaptersBody);
        self::assertStringContainsString('2 345', $chaptersBody);
    }

    public function testBookAndChapterCrudSanitizesContent(): void
    {
        $create = $this->request(
            'POST',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            body: [
                'type' => 'textbook',
                'title' => 'PHP для профи',
                'slug' => 'php-pro',
                'subtitle' => 'Практический курс',
                'annotation' => 'Учебник о современном PHP.',
                'meta_description' => 'Описание учебника',
                'status' => 'draft',
                'published_at' => '',
                'sort_order' => '3',
            ],
        );

        self::assertSame(302, $create->getStatusCode());
        $book = Book::query()->where('slug', 'php-pro')->first();
        self::assertNotNull($book);
        self::assertSame('/admin/books/' . $book->id . '/chapters', $create->getHeaderLine('Location'));
        self::assertSame(BookType::Textbook, $book->type);
        self::assertSame(BookStatus::Draft, $book->status);
        self::assertSame($this->userId, (int) $book->author_id);
        self::assertSame('Практический курс', $book->subtitle);
        self::assertSame('Учебник о современном PHP.', $book->annotation);
        self::assertSame('Описание учебника', $book->meta_description);
        self::assertSame(3, $book->sort_order);

        $duplicate = $this->request(
            'POST',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            body: [
                'type' => 'book',
                'title' => 'PHP для профи',
                'slug' => 'php-pro',
                'status' => 'draft',
                'sort_order' => '0',
            ],
        );
        self::assertSame(302, $duplicate->getStatusCode());
        self::assertNotNull(Book::query()->where('slug', 'php-pro-2')->first());

        $chapterCreate = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request, ['bookId' => (string) $book->id]),
            body: [
                'title' => 'Введение',
                'slug' => '',
                'content' => '<p>Текст</p><script>alert(1)</script><a href="javascript:alert(2)">bad</a>',
                'sort_order' => '1',
            ],
        );

        self::assertSame(302, $chapterCreate->getStatusCode());
        $chapter = BookChapter::query()->where('book_id', $book->id)->first();
        self::assertNotNull($chapter);
        self::assertSame('Введение', $chapter->title);
        self::assertSame('vvedenie', $chapter->slug);
        self::assertStringContainsString('<p>Текст</p>', (string) $chapter->content);
        self::assertStringNotContainsString('<script', (string) $chapter->content);
        self::assertStringNotContainsString('javascript:', (string) $chapter->content);

        $chapterDuplicate = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request, ['bookId' => (string) $book->id]),
            body: [
                'title' => 'Введение',
                'slug' => 'vvedenie',
                'content' => '<p>Ещё глава</p>',
                'sort_order' => '2',
            ],
        );
        self::assertSame(302, $chapterDuplicate->getStatusCode());
        self::assertNotNull(BookChapter::query()->where('book_id', $book->id)->where('slug', 'vvedenie-2')->first());

        $edit = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/edit',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $book->id]),
        );
        $editBody = (string) $edit->getBody();

        self::assertSame(200, $edit->getStatusCode());
        self::assertStringContainsString('PHP для профи', $editBody);
        self::assertStringContainsString('Учебник о современном PHP.', $editBody);
        self::assertStringContainsString('Главы книги', $editBody);

        $update = $this->request(
            'POST',
            '/admin/books/' . $book->id,
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $book->id]),
            body: [
                'type' => 'book',
                'title' => 'PHP для профи. Издание 2',
                'slug' => 'php-pro',
                'subtitle' => '',
                'annotation' => 'Обновлённая аннотация',
                'meta_description' => '',
                'status' => 'draft',
                'published_at' => '',
                'sort_order' => '5',
            ],
        );
        self::assertSame(302, $update->getStatusCode());

        $updated = Book::query()->find($book->id);
        self::assertSame('PHP для профи. Издание 2', $updated?->title);
        self::assertSame(BookType::Book, $updated?->type);
        self::assertNull($updated?->subtitle);
        self::assertSame(5, $updated?->sort_order);

        $chaptersIndex = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['bookId' => (string) $book->id]),
        );
        $chaptersBody = (string) $chaptersIndex->getBody();
        self::assertSame(200, $chaptersIndex->getStatusCode());
        self::assertStringContainsString('Введение', $chaptersBody);
        self::assertStringContainsString('vvedenie-2', $chaptersBody);

        $chapterEdit = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/edit',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertSame(200, $chapterEdit->getStatusCode());
        self::assertStringContainsString('Введение', (string) $chapterEdit->getBody());

        $chapterUpdate = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id,
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
            body: [
                'title' => 'Введение (обновлено)',
                'slug' => 'vvedenie',
                'content' => '<p>Новый текст</p><img src="javascript:alert(3)">',
                'sort_order' => '4',
            ],
        );
        self::assertSame(302, $chapterUpdate->getStatusCode());
        $updatedChapter = BookChapter::query()->find($chapter->id);
        self::assertSame('Введение (обновлено)', $updatedChapter?->title);
        self::assertSame(4, $updatedChapter?->sort_order);
        self::assertStringNotContainsString('javascript:', (string) $updatedChapter?->content);
        self::assertStringContainsString('<p>Новый текст</p>', (string) $updatedChapter?->content);
    }

    public function testBookAndChapterSaveRevisionHistoryAndRestore(): void
    {
        $create = $this->request(
            'POST',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            body: [
                'type' => 'book',
                'title' => 'Книга версий',
                'slug' => 'revision-book',
                'subtitle' => 'Первая редакция',
                'annotation' => 'Аннотация 1',
                'meta_description' => 'Meta 1',
                'status' => 'draft',
                'published_at' => '',
                'sort_order' => '1',
            ],
        );
        self::assertSame(302, $create->getStatusCode());

        $book = Book::query()->where('slug', 'revision-book')->first();
        self::assertNotNull($book);

        $bookRevisions = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_BOOK)
            ->where('revisionable_id', $book->id)
            ->orderBy('revision_number')
            ->get();
        self::assertCount(1, $bookRevisions);
        self::assertSame('Книга версий', $bookRevisions[0]->snapshot['title'] ?? null);
        $firstBookRevisionId = (int) $bookRevisions[0]->id;

        $update = $this->request(
            'POST',
            '/admin/books/' . $book->id,
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $book->id]),
            body: [
                'type' => 'book',
                'title' => 'Книга версий 2',
                'slug' => 'revision-book',
                'subtitle' => 'Вторая редакция',
                'annotation' => 'Аннотация 2',
                'meta_description' => 'Meta 2',
                'status' => 'draft',
                'published_at' => '',
                'sort_order' => '1',
            ],
        );
        self::assertSame(302, $update->getStatusCode());

        $bookRevisions = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_BOOK)
            ->where('revisionable_id', $book->id)
            ->orderBy('revision_number')
            ->get();
        self::assertCount(2, $bookRevisions);
        self::assertSame([1, 2], $bookRevisions->pluck('revision_number')->all());

        $chapterCreate = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request, ['bookId' => (string) $book->id]),
            body: [
                'title' => 'Глава версий',
                'slug' => 'revision-chapter',
                'content' => '<p>Первый текст главы</p>',
                'sort_order' => '1',
            ],
        );
        self::assertSame(302, $chapterCreate->getStatusCode());

        $chapter = BookChapter::query()->where('slug', 'revision-chapter')->first();
        self::assertNotNull($chapter);
        $chapterRevisions = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_CHAPTER)
            ->where('revisionable_id', $chapter->id)
            ->orderBy('revision_number')
            ->get();
        self::assertCount(1, $chapterRevisions);
        $firstChapterRevisionId = (int) $chapterRevisions[0]->id;

        $chapterUpdate = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id,
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
            body: [
                'title' => 'Глава версий 2',
                'slug' => 'revision-chapter',
                'content' => '<p>Второй текст главы</p>',
                'sort_order' => '1',
            ],
        );
        self::assertSame(302, $chapterUpdate->getStatusCode());
        self::assertSame(
            2,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_CHAPTER)
                ->where('revisionable_id', $chapter->id)
                ->count()
        );

        $history = $this->request(
            'GET',
            '/admin/revisions/book/' . $book->id,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'book', 'id' => (string) $book->id]),
        );
        $historyBody = (string) $history->getBody();
        self::assertSame(200, $history->getStatusCode());
        self::assertStringContainsString('История версий', $historyBody);
        self::assertStringContainsString('#2', $historyBody);
        self::assertStringContainsString('/admin/revisions/book/' . $book->id . '/' . $firstBookRevisionId . '/restore', $historyBody);

        $show = $this->request(
            'GET',
            '/admin/revisions/chapter/' . $chapter->id . '/' . $firstChapterRevisionId,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->show($request, ['type' => 'chapter', 'id' => (string) $chapter->id, 'revisionId' => (string) $firstChapterRevisionId]),
        );
        $showBody = (string) $show->getBody();
        self::assertSame(200, $show->getStatusCode());
        self::assertStringContainsString('Первый текст главы', $showBody);
        self::assertStringContainsString('&lt;p&gt;Первый текст главы&lt;/p&gt;', $showBody);

        $restoreBook = $this->request(
            'POST',
            '/admin/revisions/book/' . $book->id . '/' . $firstBookRevisionId . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'book', 'id' => (string) $book->id, 'revisionId' => (string) $firstBookRevisionId]),
        );
        self::assertSame(302, $restoreBook->getStatusCode());
        self::assertSame('/admin/revisions/book/' . $book->id, $restoreBook->getHeaderLine('Location'));
        $restoredBook = Book::query()->find($book->id);
        self::assertSame('Книга версий', $restoredBook?->title);
        self::assertSame('Первая редакция', $restoredBook?->subtitle);
        self::assertSame('Аннотация 1', $restoredBook?->annotation);
        self::assertSame('Meta 1', $restoredBook?->meta_description);
        self::assertSame(
            3,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_BOOK)
                ->where('revisionable_id', $book->id)
                ->count()
        );

        $restoreChapter = $this->request(
            'POST',
            '/admin/revisions/chapter/' . $chapter->id . '/' . $firstChapterRevisionId . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'chapter', 'id' => (string) $chapter->id, 'revisionId' => (string) $firstChapterRevisionId]),
        );
        self::assertSame(302, $restoreChapter->getStatusCode());
        self::assertSame('/admin/revisions/chapter/' . $chapter->id, $restoreChapter->getHeaderLine('Location'));
        $restoredChapter = BookChapter::query()->find($chapter->id);
        self::assertSame('Глава версий', $restoredChapter?->title);
        self::assertSame('<p>Первый текст главы</p>', $restoredChapter?->content);
        self::assertSame(
            3,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_CHAPTER)
                ->where('revisionable_id', $chapter->id)
                ->count()
        );

        $unknownTypeNotFound = false;

        try {
            $this->request(
                'GET',
                '/admin/revisions/unknown/' . $book->id,
                static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'unknown', 'id' => (string) $book->id]),
            );
        } catch (NotFoundException) {
            $unknownTypeNotFound = true;
        }

        self::assertTrue($unknownTypeNotFound);
    }

    public function testPublishRequiresChaptersAndProtectsLastChapter(): void
    {
        $book = $this->makeBook('draft-book', 'Черновик книги');

        $publish = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/publish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $book->id]),
        );
        self::assertSame(302, $publish->getStatusCode());
        self::assertSame(BookStatus::Draft, Book::query()->find($book->id)?->status);
        $flash = (new Flash($this->session))->pull();
        self::assertSame('Нельзя опубликовать книгу без глав.', $flash[0]['message'] ?? null);

        $chapter = $this->makeChapter($book->id, 'pervaya', 'Первая глава', 1);

        $publishWithChapter = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/publish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $book->id]),
        );
        self::assertSame(302, $publishWithChapter->getStatusCode());
        $published = Book::query()->find($book->id);
        self::assertSame(BookStatus::Published, $published?->status);
        self::assertNotNull($published?->published_at);
        (new Flash($this->session))->pull();

        $deleteLast = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertSame(302, $deleteLast->getStatusCode());
        self::assertNotNull(BookChapter::query()->find($chapter->id));
        $flash = (new Flash($this->session))->pull();
        self::assertSame('Нельзя удалить последнюю главу опубликованной книги.', $flash[0]['message'] ?? null);

        $second = $this->makeChapter($book->id, 'vtoraya', 'Вторая глава', 2);

        $deleteFirst = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertSame(302, $deleteFirst->getStatusCode());
        self::assertNull(BookChapter::query()->find($chapter->id));
        self::assertNotNull(BookChapter::withTrashed()->find($chapter->id)?->deleted_at);

        $deleteSecond = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $second->id . '/delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['bookId' => (string) $book->id, 'id' => (string) $second->id]),
        );
        self::assertSame(302, $deleteSecond->getStatusCode());
        self::assertNotNull(BookChapter::query()->find($second->id));
    }

    public function testPublishRedirectsBackToDashboardOrSafeFallback(): void
    {
        $bookWithChapters = $this->makeBook('redirect-book', 'Книга с редиректом');
        $this->makeChapter($bookWithChapters->id, 'glava', 'Глава', 1);

        $toDashboard = $this->request(
            'POST',
            '/admin/books/' . $bookWithChapters->id . '/publish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $bookWithChapters->id]),
            ['redirect' => '/admin'],
        );
        self::assertSame(302, $toDashboard->getStatusCode());
        self::assertSame('/admin', $toDashboard->getHeaderLine('Location'));
        (new Flash($this->session))->pull();

        $bookWithUnsafeRedirect = $this->makeBook('redirect-book-2', 'Вторая книга с редиректом');
        $this->makeChapter($bookWithUnsafeRedirect->id, 'glava-2', 'Глава', 1);

        $unsafe = $this->request(
            'POST',
            '/admin/books/' . $bookWithUnsafeRedirect->id . '/publish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $bookWithUnsafeRedirect->id]),
            ['redirect' => 'https://evil.example/'],
        );
        self::assertSame(302, $unsafe->getStatusCode());
        self::assertSame('/admin/books/' . $bookWithUnsafeRedirect->id . '/edit', $unsafe->getHeaderLine('Location'));
    }

    public function testTrashRestoreAndSlugConflictsForBookAndChapter(): void
    {
        $book = $this->makeBook('guide', 'Руководство');
        $chapter = $this->makeChapter($book->id, 'intro', 'Введение', 1);
        $secondChapter = $this->makeChapter($book->id, 'main', 'Основная часть', 2);

        $deleteChapter = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertSame(302, $deleteChapter->getStatusCode());
        self::assertNull(BookChapter::query()->find($chapter->id));

        $chapterTrash = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters?trashed=1',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['bookId' => (string) $book->id]),
            query: ['trashed' => '1'],
        );
        self::assertSame(200, $chapterTrash->getStatusCode());
        self::assertStringContainsString('Введение', (string) $chapterTrash->getBody());

        $replacementChapter = $this->makeChapter($book->id, 'intro', 'Новое введение', 3);

        $restoreChapter = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/restore',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertSame(302, $restoreChapter->getStatusCode());
        $restoredChapter = BookChapter::query()->find($chapter->id);
        self::assertNotNull($restoredChapter);
        self::assertSame('intro-2', $restoredChapter?->slug);
        $flash = (new Flash($this->session))->pull();
        self::assertStringContainsString('Новый slug: intro-2', $flash[0]['message'] ?? '');

        $deleteBook = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $book->id]),
        );
        self::assertSame(302, $deleteBook->getStatusCode());
        self::assertNull(Book::query()->find($book->id));
        self::assertNull(BookChapter::query()->find($secondChapter->id));
        self::assertNotNull(BookChapter::withTrashed()->find($secondChapter->id)?->deleted_at);

        $trash = $this->request(
            'GET',
            '/admin/books?trashed=1',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['trashed' => '1'],
        );
        self::assertSame(200, $trash->getStatusCode());
        self::assertStringContainsString('Руководство', (string) $trash->getBody());
        self::assertStringContainsString('В корзине', (string) $trash->getBody());

        $replacementBook = $this->makeBook('guide', 'Новое руководство');

        $restoreBook = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/restore',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['id' => (string) $book->id]),
        );
        self::assertSame(302, $restoreBook->getStatusCode());
        $restoredBook = Book::query()->find($book->id);
        self::assertNotNull($restoredBook);
        self::assertSame('guide-2', $restoredBook?->slug);
        self::assertNotNull(BookChapter::query()->find($secondChapter->id));

        $forceChapter = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $restoredChapter->id . '/delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['bookId' => (string) $book->id, 'id' => (string) $restoredChapter->id]),
        );
        self::assertSame(302, $forceChapter->getStatusCode());

        $forceDeleteChapter = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/force-delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertSame(302, $forceDeleteChapter->getStatusCode());
        self::assertNull(BookChapter::withTrashed()->find($chapter->id));
        self::assertNotNull(BookChapter::withTrashed()->find($replacementChapter->id));

        $this->request(
            'POST',
            '/admin/books/' . $book->id . '/delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $book->id]),
        );
        $forceDeleteBook = $this->request(
            'POST',
            '/admin/books/' . $book->id . '/force-delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $book->id]),
        );
        self::assertSame(302, $forceDeleteBook->getStatusCode());
        self::assertNull(Book::withTrashed()->find($book->id));
        self::assertNull(BookChapter::withTrashed()->where('book_id', $book->id)->first());
        self::assertNotNull(Book::query()->find($replacementBook->id));
    }

    public function testBulkActionsHandleBookRulesAndRedirectFallback(): void
    {
        $withChapter = $this->makeBook('bulk-book', 'Книга с главой');
        $chapter = $this->makeChapter($withChapter->id, 'bulk-chapter', 'Глава книги', 1);
        $withoutChapter = $this->makeBook('bulk-empty', 'Книга без глав');

        $publish = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: [
                'action' => 'publish',
                'ids' => [(string) $withChapter->id, (string) $withoutChapter->id],
                'redirect' => '/admin/books?status=draft',
            ],
        );
        self::assertSame(302, $publish->getStatusCode());
        self::assertSame('/admin/books?status=draft', $publish->getHeaderLine('Location'));
        self::assertSame(BookStatus::Published, Book::query()->find($withChapter->id)?->status);
        self::assertSame(BookStatus::Draft, Book::query()->find($withoutChapter->id)?->status);
        $flash = (new Flash($this->session))->pull();
        self::assertSame('«Книга без глав»: Нельзя опубликовать книгу без глав.', $flash[0]['message'] ?? null);
        self::assertSame('Опубликовано 1 книга.', $flash[1]['message'] ?? null);

        $unpublish = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: [
                'action' => 'unpublish',
                'ids' => [(string) $withChapter->id, (string) $withoutChapter->id],
            ],
        );
        self::assertSame(302, $unpublish->getStatusCode());
        self::assertSame(BookStatus::Draft, Book::query()->find($withChapter->id)?->status);
        $flash = (new Flash($this->session))->pull();
        self::assertSame('«Книга без глав» не опубликована.', $flash[0]['message'] ?? null);

        $trash = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: [
                'action' => 'trash',
                'ids' => [(string) $withChapter->id, (string) $withoutChapter->id],
            ],
        );
        self::assertSame(302, $trash->getStatusCode());
        self::assertNotNull(Book::withTrashed()->find($withChapter->id)?->deleted_at);
        self::assertNotNull(BookChapter::withTrashed()->find($chapter->id)?->deleted_at);
        self::assertNotNull(Book::withTrashed()->find($withoutChapter->id)?->deleted_at);
        (new Flash($this->session))->pull();

        $replacement = $this->makeBook('bulk-book', 'Новая книга с тем же slug');
        $restore = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: [
                'action' => 'restore',
                'ids' => [(string) $withChapter->id, (string) $withoutChapter->id],
                'redirect' => '/admin/books?trashed=1',
            ],
        );
        self::assertSame(302, $restore->getStatusCode());
        self::assertSame('/admin/books?trashed=1', $restore->getHeaderLine('Location'));
        self::assertSame('bulk-book-2', Book::query()->find($withChapter->id)?->slug);
        self::assertNotNull(BookChapter::query()->find($chapter->id));
        self::assertNotNull(Book::query()->find($withoutChapter->id));
        (new Flash($this->session))->pull();

        $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: ['action' => 'trash', 'ids' => [(string) $withChapter->id]],
        );
        (new Flash($this->session))->pull();
        $forceDelete = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: [
                'action' => 'force_delete',
                'ids' => [(string) $withChapter->id],
                'redirect' => '/admin/books?trashed=1',
            ],
        );
        self::assertSame(302, $forceDelete->getStatusCode());
        self::assertNull(Book::withTrashed()->find($withChapter->id));
        self::assertNull(BookChapter::withTrashed()->find($chapter->id));
        self::assertNotNull(Book::query()->find($replacement->id));
        (new Flash($this->session))->pull();

        $fallback = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: ['action' => 'unknown', 'redirect' => '//evil.example'],
        );
        self::assertSame('/admin/books', $fallback->getHeaderLine('Location'));
        $flash = (new Flash($this->session))->pull();
        self::assertSame('Неизвестное массовое действие.', $flash[0]['message'] ?? null);
    }

    public function testCoverUploadSurvivesSoftDeleteAndIsDeletedAfterForceDeleteWhenUnused(): void
    {
        @mkdir($this->projectDir, 0o775, true);
        $source = $this->projectDir . '/cover.png';
        $image = imagecreatetruecolor(400, 600);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 40, 80));
        imagepng($image, $source);
        imagedestroy($image);

        $create = $this->request(
            'POST',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            body: [
                'type' => 'book',
                'title' => 'С обложкой',
                'slug' => 's-obloshkoy',
                'status' => 'draft',
                'sort_order' => '0',
            ],
            files: [
                'cover' => new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png'),
            ],
        );
        self::assertSame(302, $create->getStatusCode());

        $book = Book::query()->where('slug', 's-obloshkoy')->first();
        self::assertNotNull($book);
        self::assertNotNull($book->cover_path);
        $coverAbsolute = $this->projectDir . '/public/' . $book->cover_path;
        self::assertFileExists($coverAbsolute);

        $other = $this->makeBook('other', 'Другая книга');
        $other->cover_path = $book->cover_path;
        $other->save();

        $this->request(
            'POST',
            '/admin/books/' . $book->id . '/delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $book->id]),
        );
        self::assertFileExists($coverAbsolute);

        $this->request(
            'POST',
            '/admin/books/' . $book->id . '/force-delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $book->id]),
        );
        self::assertFileExists($coverAbsolute);

        $this->request(
            'POST',
            '/admin/books/' . $other->id . '/delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $other->id]),
        );
        $this->request(
            'POST',
            '/admin/books/' . $other->id . '/force-delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $other->id]),
        );
        self::assertFileDoesNotExist($coverAbsolute);
    }

    public function testBookAndChapterPreviewRendersWithoutTrackingViews(): void
    {
        $book = $this->makeBook('preview-book', 'Черновик для предпросмотра');
        $firstChapter = $this->makeChapter($book->id, 'first', 'Первая глава', 1);
        $secondChapter = $this->makeChapter($book->id, 'second', 'Вторая глава', 2);

        $bookPreview = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/preview',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->preview($request, ['id' => (string) $book->id]),
        );
        $bookBody = (string) $bookPreview->getBody();

        self::assertSame(200, $bookPreview->getStatusCode());
        self::assertStringContainsString('Черновик для предпросмотра', $bookBody);
        self::assertStringContainsString('Предпросмотр книги', $bookBody);
        self::assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $bookBody);
        self::assertStringContainsString('/admin/books/' . $book->id . '/edit', $bookBody);
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $firstChapter->id . '/preview', $bookBody);
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $secondChapter->id . '/preview', $bookBody);

        $chapterPreview = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters/' . $firstChapter->id . '/preview',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->preview($request, ['bookId' => (string) $book->id, 'id' => (string) $firstChapter->id]),
        );
        $chapterBody = (string) $chapterPreview->getBody();

        self::assertSame(200, $chapterPreview->getStatusCode());
        self::assertStringContainsString('Первая глава', $chapterBody);
        self::assertStringContainsString('Предпросмотр главы', $chapterBody);
        self::assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $chapterBody);
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $firstChapter->id . '/edit', $chapterBody);
        self::assertStringContainsString('/admin/books/' . $book->id . '/preview', $chapterBody);
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $secondChapter->id . '/preview', $chapterBody);

        $list = $this->request(
            'GET',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
        );
        self::assertStringContainsString('/admin/books/' . $book->id . '/preview', (string) $list->getBody());

        $chaptersList = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['bookId' => (string) $book->id]),
        );
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $firstChapter->id . '/preview', (string) $chaptersList->getBody());

        $bookForm = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/edit',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $book->id]),
        );
        self::assertStringContainsString('/admin/books/' . $book->id . '/preview', (string) $bookForm->getBody());

        $chapterForm = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters/' . $firstChapter->id . '/edit',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['bookId' => (string) $book->id, 'id' => (string) $firstChapter->id]),
        );
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $firstChapter->id . '/preview', (string) $chapterForm->getBody());

        self::assertSame(0, ContentView::query()->count());
        self::assertSame(BookStatus::Draft, Book::query()->find($book->id)?->status);
    }

    public function testValidationAndCsrfProtection(): void
    {
        $invalid = $this->request(
            'POST',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            body: [
                'type' => 'unknown',
                'title' => '',
                'slug' => '',
                'subtitle' => str_repeat('a', 256),
                'meta_description' => str_repeat('b', 513),
                'status' => 'invalid',
                'published_at' => 'not-a-date',
                'sort_order' => 'abc',
            ],
        );
        $body = (string) $invalid->getBody();

        self::assertSame(200, $invalid->getStatusCode());
        self::assertStringContainsString('Укажите заголовок книги.', $body);
        self::assertStringContainsString('Выберите корректный тип книги.', $body);
        self::assertStringContainsString('Выберите корректный статус книги.', $body);
        self::assertStringContainsString('Подзаголовок не должен превышать 255 символов.', $body);
        self::assertStringContainsString('Meta description не должен превышать 512 символов.', $body);
        self::assertStringContainsString('Порядок должен быть целым числом.', $body);
        self::assertStringContainsString('Укажите корректную дату публикации.', $body);
        self::assertSame(0, Book::query()->count());

        $book = $this->makeBook('csrf-book', 'CSRF книга');

        $this->expectException(ForbiddenException::class);

        $this->request(
            'POST',
            '/admin/books/' . $book->id . '/delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $book->id]),
            csrf: false,
        );
    }

    public function testEditorCanManageOnlyOwnBooksChaptersAndRevisions(): void
    {
        $editor = $this->makeUser('Редактор', 'editor@example.com', UserRole::Editor);
        $editorId = (int) $editor->id;
        $foreign = $this->makeBook('foreign-book', 'Книга администратора');
        $own = $this->makeBook('own-book', 'Книга редактора', authorId: $editorId);
        $foreignChapter = $this->makeChapter($foreign->id, 'foreign-chapter', 'Глава администратора', 1);
        $ownChapter = $this->makeChapter($own->id, 'own-chapter', 'Глава редактора', 1);
        $trashedForeign = $this->makeBook('trashed-foreign-book', 'Чужая книга в корзине');
        $trashedForeign->delete();

        $this->revisionService()->record(ContentRevisionService::TYPE_BOOK, $foreign);
        $this->revisionService()->record(ContentRevisionService::TYPE_CHAPTER, $foreignChapter);
        $this->revisionService()->record(ContentRevisionService::TYPE_BOOK, $own);
        $foreignBookRevision = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_BOOK)
            ->where('revisionable_id', $foreign->id)
            ->firstOrFail();
        $foreignChapterRevision = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_CHAPTER)
            ->where('revisionable_id', $foreignChapter->id)
            ->firstOrFail();

        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/books/' . $foreign->id . '/edit',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id,
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $foreign->id]),
            body: ['title' => 'Взлом'],
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id . '/publish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id . '/unpublish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->unpublish($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id . '/delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $trashedForeign->id . '/restore',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['id' => (string) $trashedForeign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $trashedForeign->id . '/force-delete',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $trashedForeign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/books/' . $foreign->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['bookId' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/books/' . $foreign->id . '/chapters/create',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->create($request, ['bookId' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id . '/chapters',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request, ['bookId' => (string) $foreign->id]),
            body: ['title' => 'Взлом'],
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/books/' . $foreign->id . '/chapters/' . $foreignChapter->id . '/edit',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['bookId' => (string) $foreign->id, 'id' => (string) $foreignChapter->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id . '/chapters/' . $foreignChapter->id,
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['bookId' => (string) $foreign->id, 'id' => (string) $foreignChapter->id]),
            body: ['title' => 'Взлом'],
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/books/' . $foreign->id . '/chapters/' . $foreignChapter->id . '/delete',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['bookId' => (string) $foreign->id, 'id' => (string) $foreignChapter->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/revisions/book/' . $foreign->id,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'book', 'id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/revisions/book/' . $foreign->id . '/' . $foreignBookRevision->id . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'book', 'id' => (string) $foreign->id, 'revisionId' => (string) $foreignBookRevision->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/revisions/chapter/' . $foreignChapter->id . '/' . $foreignChapterRevision->id . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'chapter', 'id' => (string) $foreignChapter->id, 'revisionId' => (string) $foreignChapterRevision->id]),
            actorId: $editorId,
        ));

        self::assertSame(BookStatus::Draft, Book::query()->find($foreign->id)?->status);
        self::assertNotNull(BookChapter::query()->find($foreignChapter->id));
        self::assertNotNull(Book::withTrashed()->find($trashedForeign->id));

        $ownBookEdit = $this->request(
            'GET',
            '/admin/books/' . $own->id . '/edit',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $own->id]),
            actorId: $editorId,
        );
        self::assertSame(200, $ownBookEdit->getStatusCode());
        $ownChapterEdit = $this->request(
            'GET',
            '/admin/books/' . $own->id . '/chapters/' . $ownChapter->id . '/edit',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['bookId' => (string) $own->id, 'id' => (string) $ownChapter->id]),
            actorId: $editorId,
        );
        self::assertSame(200, $ownChapterEdit->getStatusCode());
        $ownPublish = $this->request(
            'POST',
            '/admin/books/' . $own->id . '/publish',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $own->id]),
            actorId: $editorId,
        );
        self::assertSame(302, $ownPublish->getStatusCode());
        self::assertSame(BookStatus::Published, Book::query()->find($own->id)?->status);

        $adminEdit = $this->request(
            'GET',
            '/admin/books/' . $own->id . '/edit',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $own->id]),
        );
        self::assertSame(200, $adminEdit->getStatusCode());

        $editorList = $this->request(
            'GET',
            '/admin/books',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['per_page' => '20'],
            actorId: $editorId,
        );
        $editorListBody = (string) $editorList->getBody();
        self::assertSame(200, $editorList->getStatusCode());
        self::assertStringContainsString('Чужой материал', $editorListBody);
        self::assertStringContainsString('value="' . $own->id . '" form="booksBulkForm"', $editorListBody);
        self::assertStringNotContainsString('value="' . $foreign->id . '" form="booksBulkForm"', $editorListBody);

        (new Flash($this->session))->pull();
        $ownBulk = $this->makeBook('bulk-own-book', 'Своя книга для корзины', authorId: $editorId);
        $foreignBulk = $this->makeBook('bulk-foreign-book', 'Чужая книга для корзины');
        $bulk = $this->request(
            'POST',
            '/admin/books/bulk',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request),
            body: ['action' => 'trash', 'ids' => [(string) $ownBulk->id, (string) $foreignBulk->id]],
            actorId: $editorId,
        );
        self::assertSame(302, $bulk->getStatusCode());
        self::assertNotNull(Book::withTrashed()->find($ownBulk->id)?->deleted_at);
        self::assertNull(Book::withTrashed()->find($foreignBulk->id)?->deleted_at);
        $flash = array_column((new Flash($this->session))->pull(), 'message');
        self::assertContains('«Чужая книга для корзины»: недостаточно прав для работы с чужим материалом.', $flash);
        self::assertContains('Перемещено в корзину 1 книга.', $flash);
    }

    private function makeUser(string $name, string $email, UserRole $role): User
    {
        $user = new User([
            'name' => $name,
            'email' => $email,
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'role' => $role,
        ]);
        $this->users->save($user);

        return $user;
    }

    private function assertForbidden(callable $callback): void
    {
        try {
            $callback();
            self::fail('Ожидался запрет доступа.');
        } catch (ForbiddenException $exception) {
            self::assertSame(403, $exception->getStatusCode());
            self::assertSame('Недостаточно прав для работы с чужим материалом.', $exception->getMessage());
        }
    }

    private function makeBook(
        string $slug,
        string $title,
        BookStatus $status = BookStatus::Draft,
        ?int $authorId = null,
    ): Book {
        return Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $authorId ?? $this->userId,
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
        ]);
    }

    private function makeChapter(int $bookId, string $slug, string $title, int $sortOrder): BookChapter
    {
        return BookChapter::query()->create([
            'book_id' => $bookId,
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>Текст главы</p>',
            'sort_order' => $sortOrder,
        ]);
    }

    public function testFormsExposeLocalAutosaveContract(): void
    {
        $book = $this->makeBook('autosave-book', 'Книга для автосохранения', BookStatus::Draft);
        $chapter = $this->makeChapter($book->id, 'autosave-chapter', 'Глава для автосохранения', 1);

        $bookCreate = $this->request(
            'GET',
            '/admin/books/create',
            static fn(BookController $controller): ResponseInterface => $controller->create(),
        );
        $bookCreateBody = (string) $bookCreate->getBody();

        self::assertSame(200, $bookCreate->getStatusCode());
        self::assertStringContainsString('data-autosave-key="book-new"', $bookCreateBody);
        self::assertStringContainsString('data-autosave-panel', $bookCreateBody);
        self::assertStringContainsString('/assets/js/admin-autosave.js', $bookCreateBody);

        $bookEdit = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/edit',
            static fn(BookController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $book->id]),
        );
        self::assertStringContainsString('data-autosave-key="book-' . $book->id . '"', (string) $bookEdit->getBody());

        $chapterCreate = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters/create',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->create($request, ['bookId' => (string) $book->id]),
        );
        $chapterCreateBody = (string) $chapterCreate->getBody();
        self::assertSame(200, $chapterCreate->getStatusCode());
        self::assertStringContainsString('data-autosave-key="book-' . $book->id . '-chapter-new"', $chapterCreateBody);
        self::assertStringContainsString('data-autosave-panel', $chapterCreateBody);

        $chapterEdit = $this->request(
            'GET',
            '/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/edit',
            static fn(BookChapterController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['bookId' => (string) $book->id, 'id' => (string) $chapter->id]),
        );
        self::assertStringContainsString(
            'data-autosave-key="book-' . $book->id . '-chapter-' . $chapter->id . '"',
            (string) $chapterEdit->getBody()
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, UploadedFile> $files
     */
    private function request(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
        array $query = [],
        array $files = [],
        bool $csrf = true,
        ?int $actorId = null,
    ): ResponseInterface {
        $_SESSION['auth_user_id'] = $actorId ?? $this->userId;

        $authService = new AuthService(
            $this->session,
            $this->users,
            new LoginThrottle($this->throttleDir)
        );
        $flash = new Flash($this->session);
        $frontView = $this->frontView($flash);

        $isChapter = str_contains($uri, '/chapters');
        $seoService = new SeoService([
            'name' => 'Тестовый блог',
            'author' => 'Автор',
            'description' => 'Описание блога',
            'url' => 'https://example.com',
            'assets_base' => '',
        ]);
        if (str_contains($uri, '/admin/revisions/')) {
            $controller = new RevisionController(
                $authService,
                $flash,
                $frontView,
                $this->revisionService(),
            );
        } elseif ($isChapter) {
            $controller = new BookChapterController(
                $authService,
                $flash,
                $frontView,
                new BookRepository(),
                new BookChapterRepository(),
                new BookService(new BookRepository(), new BookChapterRepository()),
                new ContentSanitizer(),
                new ViewService(new ViewRepository()),
                new CategoryService(new CategoryRepository()),
                new TagRepository(),
                $seoService,
                $this->revisionService(),
            );
        } else {
            $controller = new BookController(
                $authService,
                $flash,
                $frontView,
                new BookRepository(),
                new BookService(new BookRepository(), new BookChapterRepository()),
                new BookCoverService($this->projectDir),
                $this->mediaManagerService(),
                new MediaReferenceService(new ArticleRepository(), new BookRepository()),
                new PaginationPresenter(),
                new ViewService(new ViewRepository()),
                new CategoryService(new CategoryRepository()),
                new TagRepository(),
                new UserRepository(),
                $seoService,
                new RedirectValidator(),
                $this->revisionService(),
            );
        }

        $request = new ServerRequest(
            uri: $uri,
            method: $method,
            uploadedFiles: $files,
            queryParams: $query,
            parsedBody: $method === 'POST' ? $body : null,
        );

        if ($csrf && $method === 'POST') {
            $request = $request->withHeader('X-CSRF-Token', $this->csrf->token());
        }

        $core = new class ($action, $controller) implements RequestHandlerInterface {
            /** @var callable */
            private $action;

            public function __construct(callable $action, private readonly object $controller)
            {
                $this->action = $action;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->action)($this->controller, $request);
            }
        };

        $authMiddleware = new AuthMiddleware($authService);
        $withAuth = new class ($authMiddleware, $core) implements RequestHandlerInterface {
            public function __construct(
                private readonly AuthMiddleware $middleware,
                private readonly RequestHandlerInterface $next,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->middleware->process($request, $this->next);
            }
        };

        return (new CsrfMiddleware($this->csrf))->process($request, $withAuth);
    }

    private function revisionService(): ContentRevisionService
    {
        return new ContentRevisionService(
            new ContentRevisionRepository(),
            new ArticleRepository(),
            new BookRepository(),
            new BookChapterRepository(),
            new PageRepository(),
            new ContentSanitizer(),
            $this->projectDir,
        );
    }

    private function mediaManagerService(): MediaManagerService
    {
        $thumbnails = new MediaThumbnailService($this->projectDir);

        return new MediaManagerService(
            $this->projectDir,
            new CoverImageService($this->projectDir, $thumbnails, new ImageOptimizationService()),
            $thumbnails,
            new MediaTrashService($this->projectDir, $thumbnails),
            new MediaMetadataService($this->projectDir),
            new ImageOptimizationService(),
        );
    }

    private function frontView(Flash $flash): FrontView
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'cache' => false,
            'debug' => false,
        ]);
        $twig->addGlobal('site', [
            'name' => 'Тестовый блог',
            'author' => 'Автор',
            'description' => 'Описание блога',
            'url' => 'https://example.com',
        ]);
        $twig->addGlobal('assets_base', '');
        $twig->addGlobal('year', 2026);
        $twig->addGlobal('default_description', 'Описание блога');
        $twig->addGlobal('nav', []);
        $twig->addGlobal('socials', []);
        $twig->addGlobal('contacts', []);
        $twig->addGlobal('footer_pages', []);
        $twig->addGlobal('footer_links', []);
        $twig->addGlobal('admin_nav', []);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', $this->csrf->token());
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('flash', $flash);
        $twig->addGlobal('current_user', null);

        return new FrontView($twig);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
