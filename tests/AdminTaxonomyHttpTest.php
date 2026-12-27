<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\CategoryController;
use App\Controllers\Admin\TagController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminTaxonomyHttpTest extends TestCase
{
    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private UserRepository $userRepository;
    private int $adminId;

    protected function setUp(): void
    {
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-taxonomy-throttle-' . bin2hex(random_bytes(6));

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

    public function testCategoryDeleteRequiresConfirmationAndDetachesArticles(): void
    {
        $category = Category::query()->create([
            'name' => 'PHP',
            'slug' => 'php',
            'sort_order' => 0,
        ]);
        $active = $this->article('active', 'Активная статья');
        $trashed = $this->article('trashed', 'Удалённая статья');
        $active->categories()->attach($category->id);
        $trashed->categories()->attach($category->id);
        $trashed->delete();

        $list = $this->request(
            'GET',
            '/admin/categories',
            new CategoryController(
                $this->authService(),
                new Flash($this->session),
                $this->frontView(),
                new CategoryService(new CategoryRepository()),
            ),
            static fn(CategoryController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index(),
        );
        $listBody = (string) $list->getBody();

        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('Будет отвязано 2 статьи', $listBody);
        self::assertStringContainsString('name="confirm_detach" value="1"', $listBody);

        $rejected = $this->request(
            'POST',
            '/admin/categories/' . $category->id . '/delete',
            $this->categoryController(),
            static fn(CategoryController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
        );

        self::assertSame(302, $rejected->getStatusCode());
        self::assertSame('/admin/categories', $rejected->getHeaderLine('Location'));
        self::assertNotNull(Category::query()->find($category->id));
        self::assertFlashContains('warning', 'Будет отвязано 2 статьи.');

        $deleted = $this->request(
            'POST',
            '/admin/categories/' . $category->id . '/delete',
            $this->categoryController(),
            static fn(CategoryController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
            ['confirm_detach' => '1'],
        );

        self::assertSame(302, $deleted->getStatusCode());
        self::assertNull(Category::query()->find($category->id));
        self::assertNotNull(Article::query()->find($active->id));
        self::assertNotNull(Article::withTrashed()->find($trashed->id));
        self::assertSame(0, $active->categories()->count());
        self::assertSame(0, Article::withTrashed()->findOrFail($trashed->id)->categories()->count());
        self::assertFlashContains('success', 'Отвязано статей: 2.');
    }

    public function testTagDeleteRequiresConfirmationAndKeepsArticle(): void
    {
        $tag = Tag::query()->create([
            'name' => 'PHP',
            'slug' => 'php',
        ]);
        $article = $this->article('tagged', 'Статья с тегом');
        $article->tags()->attach($tag->id);

        $list = $this->request(
            'GET',
            '/admin/tags',
            new TagController(
                $this->authService(),
                new Flash($this->session),
                $this->frontView(),
                new TagRepository(),
            ),
            static fn(TagController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index(),
        );
        $listBody = (string) $list->getBody();

        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('Будет отвязано 1 статья', $listBody);
        self::assertStringContainsString('name="confirm_detach" value="1"', $listBody);

        $rejected = $this->request(
            'POST',
            '/admin/tags/' . $tag->id . '/delete',
            $this->tagController(),
            static fn(TagController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
        );

        self::assertSame(302, $rejected->getStatusCode());
        self::assertNotNull(Tag::query()->find($tag->id));
        self::assertFlashContains('warning', 'Будет отвязано 1 статья.');

        $deleted = $this->request(
            'POST',
            '/admin/tags/' . $tag->id . '/delete',
            $this->tagController(),
            static fn(TagController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
            ['confirm_detach' => '1'],
        );

        self::assertSame(302, $deleted->getStatusCode());
        self::assertNull(Tag::query()->find($tag->id));
        self::assertNotNull(Article::query()->find($article->id));
        self::assertSame(0, $article->tags()->count());
        self::assertFlashContains('success', 'Отвязано статей: 1.');
    }

    public function testUnlinkedTermsDeleteWithoutConfirmation(): void
    {
        $category = Category::query()->create([
            'name' => 'Пустая',
            'slug' => 'empty',
            'sort_order' => 0,
        ]);
        $tag = Tag::query()->create([
            'name' => 'Пустой',
            'slug' => 'empty',
        ]);

        $this->request(
            'POST',
            '/admin/categories/' . $category->id . '/delete',
            $this->categoryController(),
            static fn(CategoryController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
        );
        self::assertFlashContains('success', 'Категория удалена.');

        $this->request(
            'POST',
            '/admin/tags/' . $tag->id . '/delete',
            $this->tagController(),
            static fn(TagController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => '1']),
        );
        self::assertFlashContains('success', 'Тег удалён.');

        self::assertNull(Category::query()->find($category->id));
        self::assertNull(Tag::query()->find($tag->id));
    }

    private function article(string $slug, string $title): Article
    {
        return Article::query()->create([
            'author_id' => $this->adminId,
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Draft,
        ]);
    }

    private function categoryController(): CategoryController
    {
        return new CategoryController(
            $this->authService(),
            new Flash($this->session),
            $this->frontView(),
            new CategoryService(new CategoryRepository()),
        );
    }

    private function tagController(): TagController
    {
        return new TagController(
            $this->authService(),
            new Flash($this->session),
            $this->frontView(),
            new TagRepository(),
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

    /**
     * @param array<string, mixed> $body
     */
    private function request(
        string $method,
        string $uri,
        object $controller,
        callable $action,
        array $body = [],
        bool $csrf = true,
    ): ResponseInterface {
        $_SESSION['auth_user_id'] = $this->adminId;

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
            private object $controller;

            public function __construct(callable $action, object $controller)
            {
                $this->action = $action;
                $this->controller = $controller;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->action)($this->controller, $request);
            }
        };

        $authMiddleware = new AuthMiddleware($this->authService());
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

    private function frontView(): FrontView
    {
        $flash = new Flash($this->session);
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
