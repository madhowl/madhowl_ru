<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\SystemController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\User;
use App\Repositories\SystemStatusRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\SystemStatusService;
use App\Services\TaskStatusService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Laminas\Diactoros\ServerRequest;
use League\Route\Http\Exception\ForbiddenException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminSystemHttpTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $siteConfig;

    private string $projectDir;
    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private Capsule $capsule;
    private int $userId;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-admin-system-' . bin2hex(random_bytes(6));
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-system-throttle-' . bin2hex(random_bytes(6));
        $this->siteConfig = require dirname(__DIR__) . '/config/site.php';

        foreach ([
            'storage/cache/twig/nested',
            'storage/cache/task-status',
            'storage/logs',
            'storage/media-meta',
            'storage/trash/media',
            'storage/backups',
            'public/images/posts',
            'public/uploads/editor',
            'public/uploads/thumbs',
        ] as $directory) {
            mkdir($this->projectDir . '/' . $directory, 0o775, true);
        }

        file_put_contents($this->projectDir . '/.env', "APP_ENV=testing\n");
        file_put_contents($this->projectDir . '/public/images/posts/cover.jpg', str_repeat('c', 120));
        file_put_contents($this->projectDir . '/public/uploads/editor/image.png', str_repeat('i', 80));
        file_put_contents($this->projectDir . '/storage/backups/backup-20261220-010203.zip', str_repeat('z', 300));
        file_put_contents($this->projectDir . '/storage/cache/twig/compiled.php', 'cache-1');
        file_put_contents($this->projectDir . '/storage/cache/twig/nested/other.php', 'cache-2');

        $taskStatus = new TaskStatusService($this->projectDir);
        $taskStatus->success(TaskStatusService::TASK_BACKUP, 'Архив создан: таблиц 12, строк 345, файлов 6.');
        $taskStatus->failure(TaskStatusService::TASK_CLEANUP_MEDIA_TRASH, 'Ошибка очистки корзины медиатеки: нет прав.');
        $taskStatus->success(TaskStatusService::TASK_CLEANUP_ADMIN_ACTIONS, 'Удалено записей журнала действий: 3 (старше 90 дн.).');

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        Schema::create($this->capsule, true);
        $_SESSION = [];

        $user = User::query()->create([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->userId = (int) $user->id;
        $_SESSION['auth_user_id'] = $this->userId;

        $this->session = new Session();
        $this->csrf = new Csrf($this->session);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $this->removeDirectory($this->projectDir);
        $this->removeDirectory($this->throttleDir);
    }

    public function testSystemPageRendersEnvironmentStatusesAndNoBackupLaunchForm(): void
    {
        self::assertContains(
            ['key' => 'system', 'label' => 'Система', 'url' => '/admin/system', 'icon' => 'bi-cpu'],
            $this->siteConfig['admin_nav'],
        );

        $response = $this->systemRequest('GET', '/admin/system', static fn(SystemController $controller): ResponseInterface => $controller->index());
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('PHP и окружение', $body);
        self::assertStringContainsString(PHP_VERSION, $body);
        self::assertStringContainsString('Расширения', $body);
        self::assertStringContainsString('База данных', $body);
        self::assertStringContainsString('SQLite', $body);
        self::assertStringContainsString('Медиатека', $body);
        self::assertStringContainsString('public/images/posts', $body);
        self::assertStringContainsString('Резервные копии', $body);
        self::assertStringContainsString('backup-20261220-010203.zip', $body);
        self::assertStringContainsString('Свободное место', $body);
        self::assertStringContainsString('Права на запись', $body);
        self::assertStringContainsString('0 проблем', $body);
        self::assertStringContainsString('Cron-задачи', $body);
        self::assertStringContainsString('Архив создан: таблиц 12, строк 345, файлов 6.', $body);
        self::assertStringContainsString('Ошибка очистки корзины медиатеки: нет прав.', $body);
        self::assertStringContainsString('Удалено записей журнала действий: 3 (старше 90 дн.).', $body);
        self::assertStringContainsString('Успешно', $body);
        self::assertStringContainsString('Ошибка', $body);
        self::assertStringContainsString('Кэш Twig', $body);
        self::assertStringContainsString('2 файлов · 14 Б', $body);

        self::assertStringContainsString('href="/admin/system" class="active" aria-current="page"', $body);
        self::assertStringContainsString('action="/admin/system/clear-cache" method="post"', $body);
        self::assertStringContainsString('name="_token" value="' . $this->csrf->token() . '"', $body);
        self::assertStringContainsString('Резервные копии создаются только из командной строки и cron', $body);
        self::assertStringContainsString('Запуск резервного копирования из веб-интерфейса', $body);
        self::assertDoesNotMatchRegularExpression('/action="[^"]*backup/i', $body);
        self::assertStringNotContainsString('Запустить резервное копирование', $body);
    }

    public function testSystemPageShowsRecentErrorsAndEscapesLogOutput(): void
    {
        $logFile = $this->projectDir . '/storage/logs/app-2026-12-21.log';
        file_put_contents(
            $logFile,
            json_encode([
                'timestamp' => '2026-12-21T10:16:00+00:00',
                'level' => 'error',
                'message' => 'Сбой <script>alert(1)</script>',
                'context' => [
                    'exception' => 'RuntimeException',
                    'file' => $this->projectDir . '/src/Service.php',
                    'line' => 42,
                    'trace' => '#0 ' . $this->projectDir . '/src/Service.php:42 Demo::run()',
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $response = $this->systemRequest(
            'GET',
            '/admin/system',
            static fn(SystemController $controller): ResponseInterface => $controller->index(),
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Журнал ошибок', $body);
        self::assertStringContainsString('хранение 14 дн.', $body);
        self::assertStringContainsString('Сбой &lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringContainsString('src/Service.php:42', $body);
        self::assertStringContainsString('#0 src/Service.php:42 Demo::run()', $body);
        self::assertStringContainsString('RuntimeException', $body);
        self::assertStringContainsString('Стек вызовов', $body);
        self::assertStringNotContainsString('Сбой <script>alert(1)</script>', $body);
        self::assertStringNotContainsString($this->projectDir . '/src/Service.php', $body);
        self::assertStringNotContainsString($this->projectDir . '/storage/logs', $body);
    }

    public function testClearTwigCacheRequiresCsrfToken(): void
    {
        try {
            $this->systemRequest(
                'POST',
                '/admin/system/clear-cache',
                static fn(SystemController $controller): ResponseInterface => $controller->clearTwigCache(),
                [],
            );
            self::fail('Ожидалась ошибка CSRF для POST без токена.');
        } catch (ForbiddenException) {
        }

        self::assertFileExists($this->projectDir . '/storage/cache/twig/compiled.php');
        self::assertFileExists($this->projectDir . '/storage/cache/twig/nested/other.php');
    }

    public function testClearTwigCacheDeletesCompiledTemplatesAndRedirectsWithFlash(): void
    {
        $response = $this->systemRequest(
            'POST',
            '/admin/system/clear-cache',
            static fn(SystemController $controller): ResponseInterface => $controller->clearTwigCache(),
            ['_token' => $this->csrf->token()],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/system', $response->getHeaderLine('Location'));
        self::assertDirectoryExists($this->projectDir . '/storage/cache/twig');
        self::assertFileDoesNotExist($this->projectDir . '/storage/cache/twig/compiled.php');
        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/cache/twig/nested');
        self::assertSame([], array_values(array_diff(
            scandir($this->projectDir . '/storage/cache/twig') ?: [],
            ['.', '..'],
        )));

        $messages = (new Flash($this->session))->pull();
        self::assertCount(1, $messages);
        self::assertSame('success', $messages[0]['type']);
        self::assertSame('Кэш Twig очищен. Удалено файлов: 2.', $messages[0]['message']);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function systemRequest(
        string $method,
        string $uri,
        callable $action,
        array $body = [],
    ): ResponseInterface {
        $flash = new Flash($this->session);
        $controller = new SystemController(
            $this->authService(),
            $flash,
            $this->frontView($flash),
            $this->systemStatusService(),
        );

        $request = new ServerRequest(
            method: $method,
            uri: $uri,
            parsedBody: $method === 'POST' ? $body : null,
        );

        $core = new class ($action, $controller) implements RequestHandlerInterface {
            /** @var callable */
            private $action;

            public function __construct(callable $action, private readonly SystemController $controller)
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

    private function systemStatusService(): SystemStatusService
    {
        return new SystemStatusService(
            $this->projectDir,
            new SystemStatusRepository($this->capsule->getConnection()),
            new TaskStatusService($this->projectDir),
            'storage/backups',
        );
    }

    private function frontView(Flash $flash): FrontView
    {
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
            'role' => 'Автор',
            'avatar' => 'assets/images/avatar-admin.png',
        ]);

        return new FrontView($twig);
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
