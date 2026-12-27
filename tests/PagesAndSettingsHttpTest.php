<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\PageController as AdminPageController;
use App\Controllers\Admin\RevisionController as AdminRevisionController;
use App\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Controllers\PageController;
use App\Controllers\SitemapController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\ContentRevision;
use App\Models\Page;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\ContentRevisionRepository;
use App\Repositories\PageRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
use App\Services\SeoService;
use App\Services\SettingsService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Laminas\Diactoros\ServerRequest;
use League\Route\Http\Exception\ForbiddenException;
use League\Route\Http\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PagesAndSettingsHttpTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $siteConfig = [
        'name' => 'MADHOWL',
        'author' => 'madhowl.ru',
        'description' => 'Блог о разработке',
        'url' => 'https://example.com',
        'assets_base' => '',
        'socials' => [
            ['label' => 'Telegram', 'url' => 'https://t.me/example', 'icon' => 'bi-telegram'],
        ],
    ];

    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private int $userId;

    protected function setUp(): void
    {
        $this->throttleDir = sys_get_temp_dir() . '/mvc-pages-http-' . bin2hex(random_bytes(6));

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

        $user = User::query()->create([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->userId = (int) $user->id;

        $this->session = new Session();
        $this->csrf = new Csrf($this->session);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->throttleDir);
        $_SESSION = [];
    }

    public function testAdminPagesCrudAndContentSanitization(): void
    {
        $create = $this->adminPageRequest(
            'POST',
            '/admin/pages',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'title' => 'About company',
                'slug' => '',
                'content' => '<p>Hello</p><script>alert(1)</script><a href="javascript:alert(1)">bad</a><a href="https://example.com">ok</a>',
                'meta_description' => 'About page',
                'show_in_footer' => '1',
                'sort_order' => '5',
            ],
        );

        self::assertSame(302, $create->getStatusCode());
        self::assertSame('/admin/pages', $create->getHeaderLine('Location'));

        $page = Page::query()->where('slug', 'about-company')->first();
        self::assertNotNull($page);
        self::assertSame('About company', $page->title);
        self::assertSame('About page', $page->meta_description);
        self::assertTrue($page->show_in_footer);
        self::assertSame(5, $page->sort_order);
        self::assertStringContainsString('<p>Hello</p>', (string) $page->content);
        self::assertStringContainsString('<a href="https://example.com">ok</a>', (string) $page->content);
        self::assertStringNotContainsString('<script', (string) $page->content);
        self::assertStringNotContainsString('javascript:', (string) $page->content);

        $duplicate = $this->adminPageRequest(
            'POST',
            '/admin/pages',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'title' => 'About company',
                'slug' => 'about-company',
                'content' => '<p>Second</p>',
                'meta_description' => '',
                'sort_order' => '1',
            ],
        );
        self::assertSame(302, $duplicate->getStatusCode());
        self::assertNotNull(Page::query()->where('slug', 'about-company-2')->first());

        $index = $this->adminPageRequest(
            'GET',
            '/admin/pages',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
        );
        $indexBody = (string) $index->getBody();
        self::assertSame(200, $index->getStatusCode());
        self::assertStringContainsString('About company', $indexBody);
        self::assertStringContainsString('about-company-2', $indexBody);

        $edit = $this->adminPageRequest(
            'GET',
            '/admin/pages/' . $page->id . '/edit',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $page->id]),
        );
        self::assertSame(200, $edit->getStatusCode());
        self::assertStringContainsString('About company', (string) $edit->getBody());

        $update = $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id,
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $page->id]),
            [
                'title' => 'About updated',
                'slug' => 'about-company',
                'content' => '<p>Updated</p>',
                'meta_description' => 'Updated meta',
                'sort_order' => '2',
            ],
        );
        self::assertSame(302, $update->getStatusCode());

        $updated = Page::query()->find($page->id);
        self::assertSame('About updated', $updated?->title);
        self::assertSame('<p>Updated</p>', $updated?->content);
        self::assertFalse($updated?->show_in_footer);
        self::assertSame(2, $updated?->sort_order);

        $delete = $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id . '/delete',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $page->id]),
            ['_token' => $this->csrf->token()],
        );
        self::assertSame(302, $delete->getStatusCode());
        self::assertNull(Page::query()->find($page->id));
        self::assertNotNull(Page::withTrashed()->find($page->id));

        $trash = $this->adminPageRequest(
            'GET',
            '/admin/pages?trashed=1',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['trashed' => '1'],
        );
        $trashBody = (string) $trash->getBody();

        self::assertSame(200, $trash->getStatusCode());
        self::assertStringContainsString('Корзина страниц', $trashBody);
        self::assertStringContainsString('About updated', $trashBody);
        self::assertStringContainsString('/admin/pages/' . $page->id . '/restore', $trashBody);
        self::assertStringContainsString('/admin/pages/' . $page->id . '/force-delete', $trashBody);

        $restore = $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id . '/restore',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['id' => (string) $page->id]),
        );
        self::assertSame(302, $restore->getStatusCode());
        self::assertSame('/admin/pages', $restore->getHeaderLine('Location'));
        self::assertNotNull(Page::query()->find($page->id));

        $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id . '/delete',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $page->id]),
        );
        $forceDelete = $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id . '/force-delete',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $page->id]),
        );
        self::assertSame(302, $forceDelete->getStatusCode());
        self::assertSame('/admin/pages?trashed=1', $forceDelete->getHeaderLine('Location'));
        self::assertNull(Page::withTrashed()->find($page->id));
    }

    public function testAdminPageValidationAndCsrf(): void
    {
        $invalid = $this->adminPageRequest(
            'POST',
            '/admin/pages',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'title' => '',
                'slug' => '',
                'content' => '',
                'meta_description' => str_repeat('x', 513),
                'sort_order' => 'abc',
            ],
        );
        $body = (string) $invalid->getBody();

        self::assertSame(200, $invalid->getStatusCode());
        self::assertStringContainsString('Укажите заголовок страницы.', $body);
        self::assertStringContainsString('Meta description не должен превышать 512 символов.', $body);
        self::assertStringContainsString('Порядок должен быть целым числом.', $body);
        self::assertSame(0, Page::query()->count());

        $this->expectException(ForbiddenException::class);

        $this->adminPageRequest(
            'POST',
            '/admin/pages',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'title' => 'No CSRF',
                'slug' => 'no-csrf',
                'content' => '',
                'meta_description' => '',
                'sort_order' => '0',
            ],
            csrf: false,
        );
    }

    public function testPageRevisionsHistoryViewRestoreAndCleanup(): void
    {
        $create = $this->adminPageRequest(
            'POST',
            '/admin/pages',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'title' => 'Страница версий',
                'slug' => 'page-revisions',
                'content' => '<p>Первая версия</p>',
                'meta_description' => 'Первое описание',
                'show_in_footer' => '0',
                'sort_order' => '1',
            ],
        );
        self::assertSame(302, $create->getStatusCode());

        $page = Page::query()->where('slug', 'page-revisions')->first();
        self::assertNotNull($page);
        $firstRevision = ContentRevision::query()
            ->where('revisionable_type', ContentRevisionService::TYPE_PAGE)
            ->where('revisionable_id', $page->id)
            ->orderBy('revision_number')
            ->first();
        self::assertNotNull($firstRevision);
        self::assertSame(1, $firstRevision->revision_number);
        self::assertSame('Страница версий', $firstRevision->snapshot['title'] ?? null);

        $update = $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id,
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $page->id]),
            [
                'title' => 'Страница версий 2',
                'slug' => 'page-revisions',
                'content' => '<p>Вторая версия</p>',
                'meta_description' => 'Второе описание',
                'sort_order' => '2',
            ],
        );
        self::assertSame(302, $update->getStatusCode());
        self::assertSame(
            2,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_PAGE)
                ->where('revisionable_id', $page->id)
                ->count()
        );

        $history = $this->adminRevisionRequest(
            'GET',
            '/admin/revisions/page/' . $page->id,
            static fn(AdminRevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request, ['type' => 'page', 'id' => (string) $page->id]),
        );
        $historyBody = (string) $history->getBody();
        self::assertSame(200, $history->getStatusCode());
        self::assertStringContainsString('История версий', $historyBody);
        self::assertStringContainsString('#2', $historyBody);
        self::assertStringContainsString('/admin/revisions/page/' . $page->id . '/' . $firstRevision->id . '/restore', $historyBody);

        $show = $this->adminRevisionRequest(
            'GET',
            '/admin/revisions/page/' . $page->id . '/' . $firstRevision->id,
            static fn(AdminRevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->show($request, ['type' => 'page', 'id' => (string) $page->id, 'revisionId' => (string) $firstRevision->id]),
        );
        $showBody = (string) $show->getBody();
        self::assertSame(200, $show->getStatusCode());
        self::assertStringContainsString('Версия #1', $showBody);
        self::assertStringContainsString('&lt;p&gt;Первая версия&lt;/p&gt;', $showBody);
        self::assertStringContainsString('Восстановить версию #1', $showBody);

        $restore = $this->adminRevisionRequest(
            'POST',
            '/admin/revisions/page/' . $page->id . '/' . $firstRevision->id . '/restore',
            static fn(AdminRevisionController $controller, ServerRequestInterface $request): ResponseInterface => $controller->restore($request, ['type' => 'page', 'id' => (string) $page->id, 'revisionId' => (string) $firstRevision->id]),
        );
        self::assertSame(302, $restore->getStatusCode());
        self::assertSame('/admin/revisions/page/' . $page->id, $restore->getHeaderLine('Location'));
        $restored = Page::query()->find($page->id);
        self::assertSame('Страница версий', $restored?->title);
        self::assertSame('<p>Первая версия</p>', $restored?->content);
        self::assertSame('Первое описание', $restored?->meta_description);
        self::assertSame(
            3,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_PAGE)
                ->where('revisionable_id', $page->id)
                ->count()
        );

        $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id . '/delete',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $page->id]),
        );
        self::assertSame(
            3,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_PAGE)
                ->where('revisionable_id', $page->id)
                ->count()
        );

        $forceDelete = $this->adminPageRequest(
            'POST',
            '/admin/pages/' . $page->id . '/force-delete',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->forceDelete($request, ['id' => (string) $page->id]),
        );
        self::assertSame(302, $forceDelete->getStatusCode());
        self::assertSame(
            0,
            ContentRevision::query()
                ->where('revisionable_type', ContentRevisionService::TYPE_PAGE)
                ->where('revisionable_id', $page->id)
                ->count()
        );
    }

    public function testAdminSettingsUpdateAndValidation(): void
    {
        $edit = $this->adminSettingsRequest(
            'GET',
            '/admin/settings',
            static fn(AdminSettingsController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request),
        );
        $editBody = (string) $edit->getBody();

        self::assertSame(200, $edit->getStatusCode());
        self::assertStringContainsString('MADHOWL', $editBody);
        self::assertStringContainsString('https://t.me/example', $editBody);

        $update = $this->adminSettingsRequest(
            'POST',
            '/admin/settings',
            static fn(AdminSettingsController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            [
                'site_name' => 'Мой блог',
                'site_author' => 'Новый автор',
                'site_description' => 'Новое описание сайта',
                'contact_email' => 'hello@example.com',
                'contact_text' => 'Напишите, если есть вопросы.',
                'socials' => '[{"label":"GitHub","url":"https://github.com/example","icon":"bi-github"}]',
                'observability_backup_max_age_days' => '3',
                'observability_disk_used_percent' => '85',
            ],
        );

        self::assertSame(302, $update->getStatusCode());
        self::assertSame('/admin/settings', $update->getHeaderLine('Location'));

        $settings = $this->settingsService();
        self::assertSame('Мой блог', $settings->site()['name']);
        self::assertSame([
            'backup_max_age_days' => 3,
            'disk_used_percent' => 85,
        ], $settings->observabilityThresholds());
        self::assertSame('Новый автор', $settings->site()['author']);
        self::assertSame('Новое описание сайта', $settings->site()['description']);
        self::assertSame(
            ['email' => 'hello@example.com', 'text' => 'Напишите, если есть вопросы.'],
            $settings->contacts()
        );
        self::assertSame(
            [['label' => 'GitHub', 'url' => 'https://github.com/example', 'icon' => 'bi-github']],
            $settings->socials()
        );

        $invalid = $this->adminSettingsRequest(
            'POST',
            '/admin/settings',
            static fn(AdminSettingsController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            [
                'site_name' => '',
                'site_author' => 'Автор',
                'site_description' => '',
                'contact_email' => 'not-an-email',
                'contact_text' => '',
                'socials' => '{"invalid":true}',
                'observability_backup_max_age_days' => '0',
                'observability_disk_used_percent' => '101',
            ],
        );
        $invalidBody = (string) $invalid->getBody();

        self::assertSame(200, $invalid->getStatusCode());
        self::assertStringContainsString('Укажите название сайта.', $invalidBody);
        self::assertStringContainsString('Укажите корректный email для связи.', $invalidBody);
        self::assertStringContainsString('Соцсети должны быть JSON-массивом объектов.', $invalidBody);
        self::assertStringContainsString('Максимальный возраст резервной копии должен быть целым числом от 1 до 365 дней.', $invalidBody);
        self::assertStringContainsString('Порог заполнения диска должен быть целым числом от 1 до 100 %.', $invalidBody);
        self::assertSame('Мой блог', $this->settingsService()->site()['name']);
    }

    public function testPublicPageRendersContactsFooterPagesAndSeo(): void
    {
        Page::query()->create([
            'title' => 'О компании',
            'slug' => 'about',
            'content' => '<p>О нас</p>',
            'meta_description' => 'Информация о компании',
            'show_in_footer' => true,
            'sort_order' => 1,
        ]);

        $settings = $this->settingsService();
        $settings->save([
            SettingsService::KEY_CONTACT_EMAIL => 'hello@example.com',
            SettingsService::KEY_CONTACT_TEXT => 'Напишите мне',
            SettingsService::KEY_SOCIALS => '[{"label":"GitHub","url":"https://github.com/example","icon":"bi-github"}]',
        ]);

        $response = $this->publicPageRequest('about');
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<title>MADHOWL — О компании</title>', $body);
        self::assertStringContainsString('content="Информация о компании"', $body);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/pages/about">', $body);
        self::assertStringContainsString('<p>О нас</p>', $body);
        self::assertStringContainsString('mailto:hello@example.com', $body);
        self::assertStringContainsString('Напишите мне', $body);
        self::assertStringContainsString('href="/pages/about"', $body);
        self::assertStringContainsString('https://github.com/example', $body);
    }

    public function testPublicPageReturnsNotFoundForUnknownSlug(): void
    {
        $this->expectException(NotFoundException::class);

        $this->publicPageRequest('missing');
    }

    public function testSitemapIncludesStaticPages(): void
    {
        Page::query()->create([
            'title' => 'О компании',
            'slug' => 'about',
            'content' => '<p>О нас</p>',
            'show_in_footer' => true,
        ]);

        $flash = new Flash($this->session);
        $frontView = $this->frontView($flash, $this->settingsService());
        $controller = new SitemapController(
            new ArticleRepository(),
            new BookRepository(),
            new PageRepository(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $frontView,
            new SeoService($this->siteConfig),
        );

        $response = $controller->sitemap(new ServerRequest(method: 'GET', uri: '/sitemap.xml'));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('application/xml', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('<loc>https://example.com/pages/about</loc>', $body);
    }

    private function publicPageRequest(string $slug): ResponseInterface
    {
        $flash = new Flash($this->session);
        $controller = new PageController(
            new PageRepository(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView($flash, $this->settingsService()),
            new SeoService($this->siteConfig),
        );

        return $controller->show(
            new ServerRequest(method: 'GET', uri: '/pages/' . $slug),
            ['slug' => $slug],
        );
    }

    public function testPageFormsExposeLocalAutosaveContract(): void
    {
        $page = Page::query()->create([
            'title' => 'Страница для автосохранения',
            'slug' => 'autosave-page',
            'content' => '<p>Текст</p>',
            'meta_description' => '',
            'sort_order' => 1,
        ]);

        $create = $this->adminPageRequest(
            'GET',
            '/admin/pages/create',
            static fn(AdminPageController $controller): ResponseInterface => $controller->create(),
        );
        $createBody = (string) $create->getBody();

        self::assertSame(200, $create->getStatusCode());
        self::assertStringContainsString('data-autosave-key="page-new"', $createBody);
        self::assertStringContainsString('data-autosave-panel', $createBody);
        self::assertStringContainsString('/assets/js/admin-autosave.js', $createBody);

        $edit = $this->adminPageRequest(
            'GET',
            '/admin/pages/' . $page->id . '/edit',
            static fn(AdminPageController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $page->id]),
        );
        self::assertStringContainsString('data-autosave-key="page-' . $page->id . '"', (string) $edit->getBody());
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function adminPageRequest(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
        array $query = [],
        bool $csrf = true,
    ): ResponseInterface {
        $flash = new Flash($this->session);
        $controller = new AdminPageController(
            $this->authService(),
            $flash,
            $this->frontView($flash, $this->settingsService()),
            new PageRepository(),
            new ContentSanitizer(),
            $this->revisionService(),
        );

        return $this->runAdmin($controller, $action, $method, $uri, $body, $query, $csrf);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function adminRevisionRequest(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
        array $query = [],
        bool $csrf = true,
    ): ResponseInterface {
        $flash = new Flash($this->session);
        $controller = new AdminRevisionController(
            $this->authService(),
            $flash,
            $this->frontView($flash, $this->settingsService()),
            $this->revisionService(),
        );

        return $this->runAdmin($controller, $action, $method, $uri, $body, $query, $csrf);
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
            dirname(__DIR__),
        );
    }

    private function adminSettingsRequest(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
        array $query = [],
        bool $csrf = true,
    ): ResponseInterface {
        $flash = new Flash($this->session);
        $controller = new AdminSettingsController(
            $this->authService(),
            $flash,
            $this->frontView($flash, $this->settingsService()),
            $this->settingsService(),
        );

        return $this->runAdmin($controller, $action, $method, $uri, $body, $query, $csrf);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function runAdmin(
        object $controller,
        callable $action,
        string $method,
        string $uri,
        array $body,
        array $query,
        bool $csrf,
    ): ResponseInterface {
        $_SESSION['auth_user_id'] = $this->userId;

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

            public function __construct(callable $action, private readonly object $controller)
            {
                $this->action = $action;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->action)($this->controller, $request);
            }
        };

        $authMiddleware = new AuthMiddleware($this->authService());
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

    private function authService(): AuthService
    {
        return new AuthService(
            $this->session,
            new UserRepository(),
            new LoginThrottle($this->throttleDir),
        );
    }

    private function settingsService(): SettingsService
    {
        return new SettingsService(
            new SettingsRepository(),
            new PageRepository(),
            $this->siteConfig,
        );
    }

    private function frontView(Flash $flash, SettingsService $settings): FrontView
    {
        $site = $settings->site();
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'cache' => false,
            'debug' => false,
        ]);
        $twig->addGlobal('site', $site);
        $twig->addGlobal('assets_base', '');
        $twig->addGlobal('year', 2026);
        $twig->addGlobal('default_description', $site['description']);
        $twig->addGlobal('nav', []);
        $twig->addGlobal('socials', $settings->socials());
        $twig->addGlobal('contacts', $settings->contacts());
        $twig->addGlobal('footer_pages', $settings->footerPages());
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
