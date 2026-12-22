<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\RedirectController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\NotFoundLog;
use App\Models\RedirectRule;
use App\Models\User;
use App\Repositories\NotFoundLogRepository;
use App\Repositories\RedirectRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\NotFoundLogService;
use App\Services\RedirectService;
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

final class AdminRedirectHttpTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $siteConfig;

    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private UserRepository $userRepository;
    private int $adminId;

    protected function setUp(): void
    {
        $this->siteConfig = require dirname(__DIR__) . '/config/site.php';
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-redirects-throttle-' . bin2hex(random_bytes(6));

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

        $this->userRepository = new UserRepository();
        $admin = User::query()->create([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->adminId = (int) $admin->id;

        $this->session = new Session();
        $this->csrf = new Csrf($this->session);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->throttleDir);
        $_SESSION = [];
    }

    public function testIndexRendersRulesTabWithNavItem(): void
    {
        self::assertContains(
            ['key' => 'redirects', 'label' => 'Редиректы', 'url' => '/admin/redirects', 'icon' => 'bi-signpost-split'],
            $this->siteConfig['admin_nav'],
        );

        RedirectRule::query()->create([
            'source_path' => '/old-page',
            'target_url' => '/new-page',
            'status_code' => 301,
            'is_active' => true,
            'hits' => 5,
        ]);

        $response = $this->request(
            'GET',
            '/admin/redirects',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Редиректы и 404', $body);
        self::assertStringContainsString('href="/admin/redirects" class="active" aria-current="page"', $body);
        self::assertStringContainsString('Правила', $body);
        self::assertStringContainsString('Журнал 404', $body);
        self::assertStringContainsString('/old-page', $body);
        self::assertStringContainsString('/new-page', $body);
        self::assertStringContainsString('Активно', $body);
        self::assertStringContainsString('href="/admin/redirects/create"', $body);
        self::assertStringContainsString('action="/admin/redirects/1/delete"', $body);
        self::assertStringContainsString('name="_token" value="' . $this->csrf->token() . '"', $body);
    }

    public function testIndexRendersNotFoundTabWithCreateRedirectLink(): void
    {
        NotFoundLog::query()->create([
            'path' => '/missing-page',
            'hits' => 7,
            'last_seen_at' => Carbon::parse('2026-12-21 10:30:00 UTC'),
        ]);

        $response = $this->request(
            'GET',
            '/admin/redirects?tab=404',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index($request),
            query: ['tab' => '404'],
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('/missing-page', $body);
        self::assertStringContainsString('21.12.2026 10:30', $body);
        self::assertStringContainsString(
            'href="/admin/redirects/create?source_path=%2Fmissing-page"',
            $body
        );
        self::assertStringContainsString('action="/admin/redirects/not-found/1/delete"', $body);
        self::assertStringContainsString('action="/admin/redirects/not-found/clear"', $body);
        self::assertStringContainsString('Очистить журнал', $body);
    }

    public function testCreateFormPrefillsPathAndStoreValidatesAndNormalizes(): void
    {
        $formResponse = $this->request(
            'GET',
            '/admin/redirects/create',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->create($request),
            query: ['source_path' => '/missing-page'],
        );
        $formBody = (string) $formResponse->getBody();

        self::assertSame(200, $formResponse->getStatusCode());
        self::assertStringContainsString('value="/missing-page"', $formBody);
        self::assertStringContainsString('action="/admin/redirects"', $formBody);
        self::assertStringContainsString('301 — постоянный редирект', $formBody);
        self::assertStringContainsString('302 — временный редирект', $formBody);
        self::assertStringContainsString('308 — постоянный с сохранением метода', $formBody);

        $invalid = $this->request(
            'POST',
            '/admin/redirects',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            ['source_path' => '/old/../page', 'target_url' => 'javascript:alert(1)', 'status_code' => '307'],
        );
        $invalidBody = (string) $invalid->getBody();

        self::assertSame(200, $invalid->getStatusCode());
        self::assertStringContainsString('сегменты . или ..', $invalidBody);
        self::assertStringContainsString('должен быть локальным путём или адресом http/https', $invalidBody);
        self::assertStringContainsString('должен быть 301, 302 или 308', $invalidBody);
        self::assertSame(0, RedirectRule::query()->count());

        $stored = $this->request(
            'POST',
            '/admin/redirects',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'source_path' => '/old-link/',
                'target_url' => '/new-link',
                'status_code' => '302',
                'is_active' => '1',
            ],
        );

        self::assertSame(302, $stored->getStatusCode());
        self::assertSame('/admin/redirects', $stored->getHeaderLine('Location'));

        $rule = RedirectRule::query()->first();
        self::assertNotNull($rule);
        self::assertSame('/old-link', $rule->source_path);
        self::assertSame('/new-link', $rule->target_url);
        self::assertSame(302, $rule->status_code);
        self::assertTrue($rule->is_active);
        $this->assertFlashContains('success', 'Редирект создан.');
    }

    public function testEditUpdateAndDeleteRule(): void
    {
        $rule = RedirectRule::query()->create([
            'source_path' => '/old-article',
            'target_url' => '/new-article',
            'status_code' => 301,
            'is_active' => true,
            'hits' => 3,
        ]);

        $edit = $this->request(
            'GET',
            '/admin/redirects/' . $rule->id . '/edit',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => '1']),
        );
        $editBody = (string) $edit->getBody();

        self::assertSame(200, $edit->getStatusCode());
        self::assertStringContainsString('action="/admin/redirects/1"', $editBody);
        self::assertStringContainsString('value="/old-article"', $editBody);
        self::assertStringContainsString('value="/new-article"', $editBody);

        $update = $this->request(
            'POST',
            '/admin/redirects/1',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => '1']),
            [
                'source_path' => '/updated-article',
                'target_url' => 'https://example.com/page',
                'status_code' => '308',
            ],
        );

        self::assertSame(302, $update->getStatusCode());
        self::assertSame('/admin/redirects', $update->getHeaderLine('Location'));

        $updated = RedirectRule::query()->find($rule->id);
        self::assertNotNull($updated);
        self::assertSame('/updated-article', $updated->source_path);
        self::assertSame('https://example.com/page', $updated->target_url);
        self::assertSame(308, $updated->status_code);
        self::assertFalse($updated->is_active);
        $this->assertFlashContains('success', 'Редирект обновлён.');

        $deleted = $this->request(
            'POST',
            '/admin/redirects/1/delete',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
        );

        self::assertSame(302, $deleted->getStatusCode());
        self::assertNull(RedirectRule::query()->find($rule->id));
        $this->assertFlashContains('success', 'Редирект удалён.');
    }

    public function testMutationsRequireCsrfToken(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->request(
            'POST',
            '/admin/redirects',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            ['source_path' => '/old', 'target_url' => '/new', 'status_code' => '301'],
            false,
        );
    }

    public function testDeletesNotFoundEntryAndClearsLog(): void
    {
        $first = NotFoundLog::query()->create([
            'path' => '/first-missing',
            'hits' => 2,
            'last_seen_at' => Carbon::parse('2026-12-21 10:00:00 UTC'),
        ]);
        NotFoundLog::query()->create([
            'path' => '/second-missing',
            'hits' => 1,
            'last_seen_at' => Carbon::parse('2026-12-21 11:00:00 UTC'),
        ]);

        $deleted = $this->request(
            'POST',
            '/admin/redirects/not-found/' . $first->id . '/delete',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroyNotFound($request, ['id' => '1']),
        );

        self::assertSame(302, $deleted->getStatusCode());
        self::assertSame('/admin/redirects?tab=404', $deleted->getHeaderLine('Location'));
        self::assertNull(NotFoundLog::query()->find($first->id));
        self::assertSame(1, NotFoundLog::query()->count());
        $this->assertFlashContains('success', 'Запись журнала 404 удалена.');

        $cleared = $this->request(
            'POST',
            '/admin/redirects/not-found/clear',
            static fn(RedirectController $controller, ServerRequestInterface $request): ResponseInterface => $controller->clearNotFound($request),
        );

        self::assertSame(302, $cleared->getStatusCode());
        self::assertSame('/admin/redirects?tab=404', $cleared->getHeaderLine('Location'));
        self::assertSame(0, NotFoundLog::query()->count());
        $this->assertFlashContains('success', 'Журнал 404 очищен. Удалено записей: 1.');
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function request(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
        bool $csrf = true,
        array $query = [],
    ): ResponseInterface {
        $_SESSION['auth_user_id'] = $this->adminId;

        $request = new ServerRequest(
            method: $method,
            uri: $uri,
            queryParams: $query,
            parsedBody: $method === 'POST' ? $body : null,
        );

        if ($csrf && $method === 'POST') {
            $request = $request->withHeader('X-CSRF-Token', $this->csrf->token());
        }

        $controller = $this->controller();

        $core = new class ($action, $controller) implements RequestHandlerInterface {
            /** @var callable */
            private $action;

            public function __construct(
                callable $action,
                private readonly RedirectController $controller,
            ) {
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

    private function controller(): RedirectController
    {
        return new RedirectController(
            $this->authService(),
            new Flash($this->session),
            $this->frontView(),
            new RedirectService(new RedirectRepository()),
            new NotFoundLogService(new NotFoundLogRepository()),
        );
    }

    private function authService(): AuthService
    {
        return new AuthService(
            $this->session,
            $this->userRepository,
            new LoginThrottle($this->throttleDir),
        );
    }

    private function frontView(): FrontView
    {
        $flash = new Flash($this->session);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'cache' => false,
            'debug' => false,
        ]);
        $site = $this->siteConfig;
        $twig->addGlobal('site', $site);
        $twig->addGlobal('assets_base', '');
        $twig->addGlobal('year', 2026);
        $twig->addGlobal('default_description', (string) $site['description']);
        $twig->addGlobal('nav', []);
        $twig->addGlobal('socials', []);
        $twig->addGlobal('contacts', []);
        $twig->addGlobal('footer_pages', []);
        $twig->addGlobal('footer_links', []);
        $twig->addGlobal('admin_nav', $site['admin_nav']);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', $this->csrf->token());
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('flash', $flash);
        $twig->addGlobal('current_user', [
            'name' => 'Администратор',
            'role' => 'Администратор',
            'avatar' => 'assets/images/avatar-admin.png',
        ]);

        return new FrontView($twig);
    }

    private function assertFlashContains(string $type, string $needle): void
    {
        $messages = (new Flash($this->session))->pull();
        $matched = false;

        foreach ($messages as $message) {
            if ($message['type'] === $type && str_contains($message['message'], $needle)) {
                $matched = true;
                break;
            }
        }

        self::assertTrue($matched, "Не найдено flash-сообщение типа {$type} с текстом «{$needle}».");
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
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
