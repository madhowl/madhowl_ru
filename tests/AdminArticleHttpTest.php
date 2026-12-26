<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\ArticleController;
use App\Controllers\Admin\RevisionController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Pagination\PaginationPresenter;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use App\Models\ContentRevision;
use App\Models\ContentView;
use App\Models\Tag;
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
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use App\Services\MediaLibrarySummaryService;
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
use League\Route\Http\Exception\ForbiddenException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminArticleHttpTest extends TestCase
{
    private string $projectDir;
    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private UserRepository $users;
    private int $userId;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-admin-article-' . bin2hex(random_bytes(6));
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-article-throttle-' . bin2hex(random_bytes(6));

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
        mkdir($this->projectDir . '/storage/cache', 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        $this->removeDirectory($this->throttleDir);
        $_SESSION = [];
    }

    public function testIndexMarksScheduledArticlesAndSeparatesFilters(): void
    {
        $this->article('live', 'Опубликованная статья', ArticleStatus::Published, Carbon::now()->subDay());
        $this->article('scheduled', 'Будущая статья', ArticleStatus::Published, Carbon::now()->addDay());
        $this->article('draft', 'Черновик статьи', ArticleStatus::Draft, null);

        $scheduled = $this->request('GET', '/admin/articles?status=scheduled', static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request), query: ['status' => 'scheduled']);
        $scheduledBody = (string) $scheduled->getBody();

        self::assertSame(200, $scheduled->getStatusCode());
        self::assertStringContainsString('Будущая статья', $scheduledBody);
        self::assertStringContainsString('Запланирована', $scheduledBody);
        self::assertStringNotContainsString('Опубликованная статья', $scheduledBody);

        $published = $this->request('GET', '/admin/articles?status=published', static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request), query: ['status' => 'published']);
        $publishedBody = (string) $published->getBody();

        self::assertSame(200, $published->getStatusCode());
        self::assertStringContainsString('Опубликованная статья', $publishedBody);
        self::assertStringNotContainsString('Будущая статья', $publishedBody);
    }

    public function testIndexFiltersByTagAuthorDatesAndSortsWithPaginationUrls(): void
    {
        $secondUser = User::query()->create([
            'name' => 'Второй автор',
            'email' => 'second@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $tag = Tag::query()->create(['name' => 'Backend', 'slug' => 'backend']);

        $older = $this->article('filter-older', 'Яблочная статья', ArticleStatus::Published, Carbon::now()->subDays(2));
        $older->author_id = $this->userId;
        $older->save();
        $older->tags()->attach($tag->id);

        $newer = $this->article('filter-newer', 'Апельсиновая статья', ArticleStatus::Published, Carbon::now()->subDay());
        $newer->author_id = $this->userId;
        $newer->save();
        $newer->tags()->attach($tag->id);

        $otherAuthor = $this->article('filter-other', 'Чужая статья', ArticleStatus::Published, Carbon::now()->subDay());
        $otherAuthor->author_id = $secondUser->id;
        $otherAuthor->save();
        $otherAuthor->tags()->attach($tag->id);

        $response = $this->request(
            'GET',
            '/admin/articles',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: [
                'tag' => (string) $tag->id,
                'author' => (string) $this->userId,
                'date_from' => Carbon::now()->subDays(3)->format('Y-m-d'),
                'date_to' => Carbon::now()->subDay()->format('Y-m-d'),
                'sort' => 'title',
                'dir' => 'asc',
                'per_page' => '10',
            ]
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Апельсиновая статья', $body);
        self::assertStringContainsString('Яблочная статья', $body);
        self::assertStringNotContainsString('Чужая статья', $body);
        self::assertLessThan(strpos($body, 'Яблочная статья'), strpos($body, 'Апельсиновая статья'));
        self::assertStringContainsString('name="tag"', $body);
        self::assertStringContainsString('name="author"', $body);
        self::assertStringContainsString('name="date_from"', $body);
        self::assertStringContainsString('name="date_to"', $body);
        self::assertStringContainsString('name="per_page"', $body);
        self::assertStringContainsString('value="10" selected', $body);
        self::assertStringContainsString('<option value="10"', $body);
        self::assertStringContainsString('<option value="20"', $body);
        self::assertStringContainsString('<option value="50"', $body);
        self::assertStringContainsString('aria-label="Выбрать все статьи"', $body);
        self::assertStringContainsString('aria-label="Выбрать статью «', $body);
        self::assertStringContainsString('role="status" aria-live="polite" aria-atomic="true"', $body);
        self::assertStringContainsString('value="title" selected', $body);
        self::assertStringContainsString('value="asc" selected', $body);

        for ($i = 1; $i <= 11; $i++) {
            $this->article('page-' . $i, 'Статья для страницы ' . $i, ArticleStatus::Draft, null);
        }

        $paged = $this->request(
            'GET',
            '/admin/articles',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: [
                'status' => 'draft',
                'sort' => 'title',
                'dir' => 'asc',
                'per_page' => '10',
                'page' => '1',
            ]
        );
        $pagedBody = (string) $paged->getBody();

        self::assertStringContainsString('/admin/articles?status=draft&amp;sort=title&amp;dir=asc&amp;per_page=10&amp;page=2', $pagedBody);
        self::assertStringContainsString('name="redirect" value="/admin/articles?status=draft&amp;sort=title&amp;dir=asc&amp;per_page=10"', $pagedBody);
    }

    public function testPreviewRendersDraftWithoutPublishingIt(): void
    {
        $article = $this->article('draft-preview', 'Черновик для предпросмотра', ArticleStatus::Draft, null);

        $response = $this->request(
            'GET',
            '/admin/articles/' . $article->id . '/preview',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->preview($request, ['id' => (string) $article->id])
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Черновик для предпросмотра', $body);
        self::assertStringContainsString('Предпросмотр статьи', $body);
        self::assertStringContainsString('noindex,nofollow', $body);
        self::assertStringContainsString('/admin/articles/' . $article->id . '/edit', $body);

        $loaded = Article::query()->find($article->id);
        self::assertSame(ArticleStatus::Draft, $loaded?->status);
        self::assertNull(Article::query()->where('slug', 'draft-preview')->where('status', ArticleStatus::Published->value)->first());
    }

    public function testIndexShowsViewCounters(): void
    {
        $article = $this->article('views', 'Статья с просмотрами', ArticleStatus::Published, Carbon::now()->subDay());

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 1234,
        ]);

        $response = $this->request('GET', '/admin/articles', static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Просмотры', $body);
        self::assertStringContainsString('1 234', $body);
    }

    public function testPublishAndUnpublishChangeStatusAndRedirectBack(): void
    {
        $draft = $this->article('draft-action', 'Черновик для публикации', ArticleStatus::Draft, null);

        $response = $this->request(
            'POST',
            '/admin/articles/' . $draft->id . '/publish',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $draft->id]),
            body: ['redirect' => '/admin/articles?status=draft'],
            csrf: true
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/articles?status=draft', $response->getHeaderLine('Location'));

        $published = Article::query()->find($draft->id);
        self::assertSame(ArticleStatus::Published, $published?->status);
        self::assertNotNull($published?->published_at);
        self::assertTrue($published?->isLive());

        $scheduledAt = Carbon::now()->addDays(3)->startOfMinute();
        $scheduled = $this->article('scheduled-action', 'Запланированная статья', ArticleStatus::Published, $scheduledAt);

        $unpublish = $this->request(
            'POST',
            '/admin/articles/' . $scheduled->id . '/unpublish',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->unpublish($request, ['id' => (string) $scheduled->id]),
            body: ['redirect' => '/admin/articles?status=scheduled'],
            csrf: true
        );

        self::assertSame(302, $unpublish->getStatusCode());
        self::assertSame('/admin/articles?status=scheduled', $unpublish->getHeaderLine('Location'));

        $unpublished = Article::query()->find($scheduled->id);
        self::assertSame(ArticleStatus::Draft, $unpublished?->status);
        self::assertSame($scheduledAt->format('Y-m-d H:i'), $unpublished?->published_at?->format('Y-m-d H:i'));
    }

    public function testPublishRejectsRequestWithoutCsrfToken(): void
    {
        $draft = $this->article('draft-csrf', 'Черновик без CSRF', ArticleStatus::Draft, null);

        $this->expectException(ForbiddenException::class);

        $this->request(
            'POST',
            '/admin/articles/' . $draft->id . '/publish',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $draft->id]),
            body: ['redirect' => '/admin/articles'],
            csrf: false
        );
    }

    public function testTrashListRestoreAndForceDeleteKeepViewsUntilFinalRemoval(): void
    {
        $article = $this->article('trash-http', 'Статья в корзине', ArticleStatus::Published, Carbon::now()->subDay());
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 7,
        ]);

        $delete = $this->request(
            'POST',
            '/admin/articles/' . $article->id . '/delete',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $article->id]),
            csrf: true
        );

        self::assertSame(302, $delete->getStatusCode());
        self::assertSame('/admin/articles', $delete->getHeaderLine('Location'));
        self::assertNull(Article::query()->find($article->id));
        self::assertNotNull(Article::withTrashed()->find($article->id));
        self::assertSame(1, ContentView::query()->where('viewable_id', $article->id)->count());

        $trash = $this->request(
            'GET',
            '/admin/articles?trashed=1',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['trashed' => '1']
        );
        $trashBody = (string) $trash->getBody();

        self::assertSame(200, $trash->getStatusCode());
        self::assertStringContainsString('Корзина статей', $trashBody);
        self::assertStringContainsString('Статья в корзине', $trashBody);
        self::assertStringContainsString('В корзине', $trashBody);
        self::assertStringContainsString('/admin/articles/' . $article->id . '/restore', $trashBody);
        self::assertStringContainsString('/admin/articles/' . $article->id . '/force-delete', $trashBody);

        $active = $this->request('GET', '/admin/articles', static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request));
        self::assertStringNotContainsString('Статья в корзине', (string) $active->getBody());

        $restore = $this->request(
            'POST',
            '/admin/articles/' . $article->id . '/restore',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['id' => (string) $article->id]),
            csrf: true
        );

        self::assertSame(302, $restore->getStatusCode());
        self::assertSame('/admin/articles', $restore->getHeaderLine('Location'));
        self::assertNotNull(Article::query()->find($article->id));

        $this->request(
            'POST',
            '/admin/articles/' . $article->id . '/delete',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $article->id]),
            csrf: true
        );
        $forceDelete = $this->request(
            'POST',
            '/admin/articles/' . $article->id . '/force-delete',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $article->id]),
            csrf: true
        );

        self::assertSame(302, $forceDelete->getStatusCode());
        self::assertSame('/admin/articles?trashed=1', $forceDelete->getHeaderLine('Location'));
        self::assertNull(Article::withTrashed()->find($article->id));
        self::assertSame(0, ContentView::query()->where('viewable_id', $article->id)->count());
    }

    public function testBulkActionsReplaceCategoriesAndHandlePerItemErrors(): void
    {
        $first = $this->article('bulk-one', 'Массовая первая', ArticleStatus::Draft, null);
        $second = $this->article('bulk-two', 'Массовая вторая', ArticleStatus::Draft, null);
        $live = $this->article('bulk-live', 'Уже опубликованная', ArticleStatus::Published, Carbon::now()->subDay());
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $second->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 11,
        ]);

        $publish = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'publish',
                'ids' => [(string) $first->id, (string) $second->id, (string) $live->id, '99999'],
                'redirect' => '/admin/articles?status=draft&page=2',
            ],
        );

        self::assertSame(302, $publish->getStatusCode());
        self::assertSame('/admin/articles?status=draft&page=2', $publish->getHeaderLine('Location'));
        self::assertSame(ArticleStatus::Published, Article::query()->find($first->id)?->status);
        self::assertNotNull(Article::query()->find($first->id)?->published_at);
        self::assertSame(ArticleStatus::Published, Article::query()->find($second->id)?->status);
        $flash = (new Flash($this->session))->pull();
        $messages = array_column($flash, 'message');
        self::assertContains('«Уже опубликованная» уже опубликована.', $messages);
        self::assertContains('Статья #99999 не найдена.', $messages);
        self::assertContains('Опубликовано 2 статьи.', $messages);

        $unpublish = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'unpublish',
                'ids' => [(string) $second->id, (string) $first->id],
                'redirect' => '/admin/articles?status=published',
            ],
        );
        self::assertSame(302, $unpublish->getStatusCode());
        self::assertSame('/admin/articles?status=published', $unpublish->getHeaderLine('Location'));
        self::assertSame(ArticleStatus::Draft, Article::query()->find($second->id)?->status);
        self::assertSame(ArticleStatus::Draft, Article::query()->find($first->id)?->status);
        (new Flash($this->session))->pull();

        $category = Category::query()->create(['name' => 'Обзоры', 'slug' => 'reviews']);
        $replace = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'replace_categories',
                'ids' => [(string) $first->id, (string) $second->id],
                'category_ids' => [(string) $category->id],
            ],
        );
        self::assertSame(302, $replace->getStatusCode());
        self::assertSame([$category->id], Article::query()->find($first->id)?->categories()->pluck('categories.id')->all());
        self::assertSame([$category->id], Article::query()->find($second->id)?->categories()->pluck('categories.id')->all());
        (new Flash($this->session))->pull();

        $invalidCategory = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'replace_categories',
                'ids' => [(string) $first->id],
                'category_ids' => ['99999'],
            ],
        );
        self::assertSame(302, $invalidCategory->getStatusCode());
        $flash = (new Flash($this->session))->pull();
        self::assertSame('Выбрана несуществующая категория.', $flash[0]['message'] ?? null);

        $trash = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'trash',
                'ids' => [(string) $first->id, (string) $second->id],
                'redirect' => '/admin/articles',
            ],
        );
        self::assertSame(302, $trash->getStatusCode());
        self::assertNotNull(Article::withTrashed()->find($first->id)?->deleted_at);
        self::assertNotNull(Article::withTrashed()->find($second->id)?->deleted_at);
        self::assertSame(1, ContentView::query()->where('viewable_id', $second->id)->count());
        (new Flash($this->session))->pull();

        $restore = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'restore',
                'ids' => [(string) $first->id, (string) $second->id],
                'redirect' => '/admin/articles?trashed=1',
            ],
        );
        self::assertSame(302, $restore->getStatusCode());
        self::assertSame('/admin/articles?trashed=1', $restore->getHeaderLine('Location'));
        self::assertNotNull(Article::query()->find($first->id));
        self::assertNotNull(Article::query()->find($second->id));
        (new Flash($this->session))->pull();

        $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: ['action' => 'trash', 'ids' => [(string) $first->id, (string) $second->id]],
        );
        (new Flash($this->session))->pull();
        $forceDelete = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: [
                'action' => 'force_delete',
                'ids' => [(string) $first->id, (string) $second->id],
                'redirect' => '/admin/articles?trashed=1',
            ],
        );
        self::assertSame(302, $forceDelete->getStatusCode());
        self::assertNull(Article::withTrashed()->find($first->id));
        self::assertNull(Article::withTrashed()->find($second->id));
        self::assertSame(0, ContentView::query()->where('viewable_id', $second->id)->count());
        (new Flash($this->session))->pull();

        $fallback = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: ['action' => 'unknown', 'redirect' => 'https://evil.example/'],
        );
        self::assertSame('/admin/articles', $fallback->getHeaderLine('Location'));
        $flash = (new Flash($this->session))->pull();
        self::assertSame('Неизвестное массовое действие.', $flash[0]['message'] ?? null);
    }

    public function testEditorCanManageOnlyOwnArticlesAndRevisions(): void
    {
        $editor = $this->makeUser('Редактор', 'editor@example.com', UserRole::Editor);
        $editorId = (int) $editor->id;
        $foreign = $this->article('foreign-article', 'Статья администратора', ArticleStatus::Draft, null);
        $own = $this->article('own-article', 'Статья редактора', ArticleStatus::Draft, null, $editorId);
        $trashedForeign = $this->article('trashed-foreign', 'Чужая статья в корзине', ArticleStatus::Draft, null);
        $trashedForeign->delete();

        $this->revisionService()->record(ContentRevisionService::TYPE_ARTICLE, $foreign);
        $this->revisionService()->record(ContentRevisionService::TYPE_ARTICLE, $own);
        $foreignRevision = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_ARTICLE)
            ->where('revisionable_id', $foreign->id)
            ->firstOrFail();
        $ownRevision = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_ARTICLE)
            ->where('revisionable_id', $own->id)
            ->firstOrFail();

        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/articles/' . $foreign->id . '/edit',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'GET',
            '/admin/articles/' . $foreign->id . '/preview',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->preview($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/articles/' . $foreign->id,
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $foreign->id]),
            body: ['title' => 'Взлом'],
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/articles/' . $foreign->id . '/publish',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/articles/' . $foreign->id . '/delete',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/articles/' . $trashedForeign->id . '/restore',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['id' => (string) $trashedForeign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->request(
            'POST',
            '/admin/articles/' . $trashedForeign->id . '/force-delete',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $trashedForeign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->revisionRequest(
            'GET',
            '/admin/revisions/article/' . $foreign->id,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'article', 'id' => (string) $foreign->id]),
            actorId: $editorId,
        ));
        $this->assertForbidden(fn() => $this->revisionRequest(
            'POST',
            '/admin/revisions/article/' . $foreign->id . '/' . $foreignRevision->id . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'article', 'id' => (string) $foreign->id, 'revisionId' => (string) $foreignRevision->id]),
            actorId: $editorId,
        ));

        self::assertSame(ArticleStatus::Draft, Article::query()->find($foreign->id)?->status);
        self::assertNotNull(Article::query()->find($foreign->id));
        self::assertNotNull(Article::withTrashed()->find($trashedForeign->id));

        $ownEdit = $this->request(
            'GET',
            '/admin/articles/' . $own->id . '/edit',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $own->id]),
            actorId: $editorId,
        );
        self::assertSame(200, $ownEdit->getStatusCode());

        $ownPublish = $this->request(
            'POST',
            '/admin/articles/' . $own->id . '/publish',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->publish($request, ['id' => (string) $own->id]),
            actorId: $editorId,
        );
        self::assertSame(302, $ownPublish->getStatusCode());
        self::assertSame(ArticleStatus::Published, Article::query()->find($own->id)?->status);

        $ownRevisions = $this->revisionRequest(
            'GET',
            '/admin/revisions/article/' . $own->id,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'article', 'id' => (string) $own->id]),
            actorId: $editorId,
        );
        self::assertSame(200, $ownRevisions->getStatusCode());

        $ownRestore = $this->revisionRequest(
            'POST',
            '/admin/revisions/article/' . $own->id . '/' . $ownRevision->id . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'article', 'id' => (string) $own->id, 'revisionId' => (string) $ownRevision->id]),
            actorId: $editorId,
        );
        self::assertSame(302, $ownRestore->getStatusCode());

        $adminEdit = $this->request(
            'GET',
            '/admin/articles/' . $own->id . '/edit',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $own->id]),
        );
        self::assertSame(200, $adminEdit->getStatusCode());

        $editorList = $this->request(
            'GET',
            '/admin/articles',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['per_page' => '20'],
            actorId: $editorId,
        );
        $editorListBody = (string) $editorList->getBody();
        self::assertSame(200, $editorList->getStatusCode());
        self::assertStringContainsString('Чужой материал', $editorListBody);
        self::assertStringContainsString('value="' . $own->id . '" form="articlesBulkForm"', $editorListBody);
        self::assertStringNotContainsString('value="' . $foreign->id . '" form="articlesBulkForm"', $editorListBody);

        (new Flash($this->session))->pull();
        $ownBulk = $this->article('bulk-own', 'Своя статья для корзины', ArticleStatus::Draft, null, $editorId);
        $foreignBulk = $this->article('bulk-foreign', 'Чужая статья для корзины', ArticleStatus::Draft, null);
        $bulk = $this->request(
            'POST',
            '/admin/articles/bulk',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->bulk($request, []),
            body: ['action' => 'trash', 'ids' => [(string) $ownBulk->id, (string) $foreignBulk->id]],
            actorId: $editorId,
        );
        self::assertSame(302, $bulk->getStatusCode());
        self::assertNotNull(Article::withTrashed()->find($ownBulk->id)?->deleted_at);
        self::assertNull(Article::withTrashed()->find($foreignBulk->id)?->deleted_at);
        $flash = array_column((new Flash($this->session))->pull(), 'message');
        self::assertContains('«Чужая статья для корзины»: недостаточно прав для работы с чужим материалом.', $flash);
        self::assertContains('Перемещено в корзину 1 статья.', $flash);
    }

    private function article(
        string $slug,
        string $title,
        ArticleStatus $status,
        ?Carbon $publishedAt,
        ?int $authorId = null,
    ): Article {
        $category = Category::query()->firstOrCreate(['slug' => 'news'], ['name' => 'Новости']);

        $article = Article::query()->create([
            'author_id' => $authorId ?? $this->userId,
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>Текст статьи</p>',
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
        $article->categories()->attach($category->id);

        return $article;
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

    public function testRevisionHistoryViewRestoreAndCsrfProtection(): void
    {
        $store = $this->request(
            'POST',
            '/admin/articles',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            body: [
                'title' => 'Версия один',
                'slug' => 'revision-http',
                'excerpt' => 'Кратко',
                'content' => '<p>Первый текст</p>',
                'status' => 'draft',
                'published_at' => '',
                'cover_path' => '',
            ],
        );
        self::assertSame(302, $store->getStatusCode());

        $article = Article::query()->where('slug', 'revision-http')->first();
        self::assertNotNull($article);

        $update = $this->request(
            'POST',
            '/admin/articles/' . $article->id,
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $article->id]),
            body: [
                'title' => 'Версия два',
                'slug' => 'revision-http',
                'excerpt' => 'Кратко 2',
                'content' => '<p>Второй текст</p>',
                'status' => 'draft',
                'published_at' => '',
                'cover_path' => '',
            ],
        );
        self::assertSame(302, $update->getStatusCode());

        $revisions = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_ARTICLE)
            ->where('revisionable_id', $article->id)
            ->orderBy('revision_number')
            ->get();
        self::assertCount(2, $revisions);
        self::assertSame([1, 2], $revisions->pluck('revision_number')->all());
        self::assertSame('Версия один', $revisions[0]->snapshot['title'] ?? null);
        $firstRevisionId = (int) $revisions[0]->id;

        $history = $this->revisionRequest(
            'GET',
            '/admin/revisions/article/' . $article->id,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'article', 'id' => (string) $article->id]),
        );
        $historyBody = (string) $history->getBody();
        self::assertSame(200, $history->getStatusCode());
        self::assertStringContainsString('История версий', $historyBody);
        self::assertStringContainsString('#2', $historyBody);
        self::assertStringContainsString('/admin/revisions/article/' . $article->id . '/' . $firstRevisionId . '/restore', $historyBody);

        $show = $this->revisionRequest(
            'GET',
            '/admin/revisions/article/' . $article->id . '/' . $firstRevisionId,
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->show($request, ['type' => 'article', 'id' => (string) $article->id, 'revisionId' => (string) $firstRevisionId]),
        );
        $showBody = (string) $show->getBody();
        self::assertSame(200, $show->getStatusCode());
        self::assertStringContainsString('Версия #1', $showBody);
        self::assertStringContainsString('Версия один', $showBody);
        self::assertStringContainsString('&lt;p&gt;Первый текст&lt;/p&gt;', $showBody);
        self::assertStringContainsString('Восстановить версию #1', $showBody);

        $restoreWithoutCsrfRejected = false;

        try {
            $this->revisionRequest(
                'POST',
                '/admin/revisions/article/' . $article->id . '/' . $firstRevisionId . '/restore',
                static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'article', 'id' => (string) $article->id, 'revisionId' => (string) $firstRevisionId]),
                csrf: false,
            );
        } catch (ForbiddenException) {
            $restoreWithoutCsrfRejected = true;
        }

        self::assertTrue($restoreWithoutCsrfRejected);
        $cachePath = $this->projectDir . '/storage/cache/media-library-summary.json';
        $this->summaryService()->summary();
        self::assertFileExists($cachePath);

        $restore = $this->revisionRequest(
            'POST',
            '/admin/revisions/article/' . $article->id . '/' . $firstRevisionId . '/restore',
            static fn(RevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'article', 'id' => (string) $article->id, 'revisionId' => (string) $firstRevisionId]),
        );
        self::assertSame(302, $restore->getStatusCode());
        self::assertSame('/admin/revisions/article/' . $article->id, $restore->getHeaderLine('Location'));
        self::assertFileDoesNotExist($cachePath);

        $restored = Article::query()->find($article->id);
        self::assertSame('Версия один', $restored?->title);
        self::assertSame('<p>Первый текст</p>', $restored?->content);
        self::assertSame(
            3,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_ARTICLE)
                ->where('revisionable_id', $article->id)
                ->count()
        );
        $flash = (new Flash($this->session))->pull();
        self::assertStringContainsString('новая версия #3', $flash[0]['message'] ?? '');
    }

    public function testArticleMutationInvalidatesMediaSummaryCache(): void
    {
        $article = $this->article('summary-cache-article', 'Статья для кэша', ArticleStatus::Draft, null);
        $cachePath = $this->projectDir . '/storage/cache/media-library-summary.json';
        $this->summaryService()->summary();
        self::assertFileExists($cachePath);

        $update = $this->request(
            'POST',
            '/admin/articles/' . $article->id,
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $article->id]),
            body: [
                'title' => 'Статья для кэша обновлена',
                'slug' => 'summary-cache-article',
                'excerpt' => 'Кратко',
                'content' => '<p>Обновлённый текст</p>',
                'status' => 'draft',
                'published_at' => '',
                'cover_path' => '',
            ],
        );

        self::assertSame(302, $update->getStatusCode());
        self::assertFileDoesNotExist($cachePath);

        $this->summaryService()->summary();
        self::assertFileExists($cachePath);
        $delete = $this->request(
            'POST',
            '/admin/articles/' . $article->id . '/delete',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $article->id]),
        );

        self::assertSame(302, $delete->getStatusCode());
        self::assertFileDoesNotExist($cachePath);
    }

    private function summaryService(): MediaLibrarySummaryService
    {
        $thumbnails = new MediaThumbnailService($this->projectDir);
        $trash = new MediaTrashService($this->projectDir, $thumbnails);

        return new MediaLibrarySummaryService(
            new MediaManagerService(
                $this->projectDir,
                new CoverImageService($this->projectDir, $thumbnails),
                $thumbnails,
                $trash,
                new MediaMetadataService($this->projectDir),
                new ImageOptimizationService(),
            ),
            new MediaReferenceService(new ArticleRepository(), new BookRepository()),
            $trash,
            $this->projectDir . '/storage/cache',
        );
    }

    public function testFormsExposeLocalAutosaveContract(): void
    {
        $article = $this->article('autosave-contract', 'Статья для автосохранения', ArticleStatus::Draft, null);

        $create = $this->request(
            'GET',
            '/admin/articles/create',
            static fn(ArticleController $controller): ResponseInterface => $controller->create(),
        );
        $createBody = (string) $create->getBody();

        self::assertSame(200, $create->getStatusCode());
        self::assertStringContainsString('data-autosave', $createBody);
        self::assertStringContainsString('data-autosave-key="article-new"', $createBody);
        self::assertStringContainsString('data-autosave-panel', $createBody);
        self::assertStringContainsString('data-autosave-restore', $createBody);
        self::assertStringContainsString('data-autosave-discard', $createBody);
        self::assertStringContainsString('/assets/js/admin-autosave.js', $createBody);

        $edit = $this->request(
            'GET',
            '/admin/articles/' . $article->id . '/edit',
            static fn(ArticleController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $article->id]),
        );
        $editBody = (string) $edit->getBody();

        self::assertSame(200, $edit->getStatusCode());
        self::assertStringContainsString('data-autosave-key="article-' . $article->id . '"', $editBody);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    private function request(
        string $method,
        string $uri,
        callable $action,
        array $query = [],
        array $body = [],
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
        $thumbnails = new MediaThumbnailService($this->projectDir);
        $controller = new ArticleController(
            $authService,
            $flash,
            $frontView,
            new ArticleRepository(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            new UserRepository(),
            new CoverImageService($this->projectDir),
            new MediaManagerService(
                $this->projectDir,
                new CoverImageService($this->projectDir, $thumbnails),
                $thumbnails,
                new MediaTrashService($this->projectDir, $thumbnails),
                new MediaMetadataService($this->projectDir),
                new ImageOptimizationService()
            ),
            new PaginationPresenter(),
            new ContentSanitizer(),
            new SeoService([
                'name' => 'Тестовый блог',
                'author' => 'Автор',
                'description' => 'Описание блога',
                'url' => 'https://example.com',
                'assets_base' => '',
            ]),
            new RedirectValidator(),
            new ViewService(new ViewRepository()),
            $this->revisionService(),
            null,
            null,
            $this->summaryService(),
        );

        $request = new ServerRequest(
            method: $method,
            uri: $uri,
            queryParams: $query,
            parsedBody: $method === 'POST' ? $body : null,
        );

        if ($csrf && $method === 'POST') {
            $request = $request->withHeader('X-CSRF-Token', $this->csrf->token());
        }

        $core = new class ($action, $controller) implements RequestHandlerInterface {
            /** @var callable */
            private $action;

            public function __construct(callable $action, private ArticleController $controller)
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
                private AuthMiddleware $middleware,
                private RequestHandlerInterface $next,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->middleware->process($request, $this->next);
            }
        };

        return (new CsrfMiddleware($this->csrf))->process($request, $withAuth);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function revisionRequest(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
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
        $controller = new RevisionController(
            $authService,
            $flash,
            $this->frontView($flash),
            $this->revisionService(),
            null,
            null,
            $this->summaryService(),
        );

        $request = new ServerRequest(
            method: $method,
            uri: $uri,
            parsedBody: $method === 'POST' ? $body : null,
        );

        if ($csrf && $method === 'POST') {
            $request = $request->withHeader('X-CSRF-Token', $this->csrf->token());
        }

        $core = new class ($action, $controller) implements RequestHandlerInterface {
            /** @var callable */
            private $action;

            public function __construct(callable $action, private RevisionController $controller)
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
                private AuthMiddleware $middleware,
                private RequestHandlerInterface $next,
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
        $twig->addGlobal('footer_links', []);
        $twig->addGlobal('admin_nav', []);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', 'token');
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
