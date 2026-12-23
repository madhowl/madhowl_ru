<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\AuditController;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Pagination\PaginationPresenter;
use App\Core\Schema;
use App\Core\Session;
use App\Models\AdminAction;
use App\Models\User;
use App\Models\UserRole;
use App\Repositories\AdminActionRepository;
use App\Repositories\UserRepository;
use App\Services\AdminActionService;
use App\Services\AuthService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminActionServiceTest extends TestCase
{
    private Capsule $capsule;
    private string $throttleDir;
    private AdminActionService $service;
    private UserRepository $userRepository;
    private User $admin;
    private User $editor;

    protected function setUp(): void
    {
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
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-action-throttle-' . bin2hex(random_bytes(6));
        $this->userRepository = new UserRepository();
        $this->admin = $this->makeUser('Администратор', 'admin@example.com', UserRole::Admin);
        $this->editor = $this->makeUser('Редактор', 'editor@example.com', UserRole::Editor);
        $this->service = new AdminActionService(new AdminActionRepository());
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_ADDR']);

        if (is_dir($this->throttleDir)) {
            foreach (glob($this->throttleDir . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->throttleDir);
        }
    }

    public function testRecordStoresActorSnapshotAndSanitizesLabel(): void
    {
        $entry = $this->service->record(
            $this->editor,
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            42,
            "  <b>Заголовок</b>\n<script>alert(1)</script>  ",
        );

        self::assertInstanceOf(AdminAction::class, $entry);
        self::assertSame((int) $this->editor->id, $entry->user_id);
        self::assertSame('Редактор', $entry->user_name);
        self::assertSame('editor@example.com', $entry->user_email);
        self::assertSame('article.update', $entry->action);
        self::assertSame('article', $entry->entity_type);
        self::assertSame(42, $entry->entity_id);
        self::assertSame('203.0.113.9', $entry->ip_address);
        self::assertNotNull($entry->created_at);
        self::assertStringContainsString('Заголовок', (string) $entry->label);
        self::assertStringNotContainsString('<', (string) $entry->label);
        self::assertStringNotContainsString('>', (string) $entry->label);
        self::assertStringNotContainsString('password', (string) $entry->label);

        $empty = $this->service->record($this->admin, '   ', 'article', 1, 'Пустое действие');
        self::assertNull($empty);
        self::assertSame(1, AdminAction::query()->count());
    }

    public function testRecordTruncatesLongLabels(): void
    {
        $entry = $this->service->record(
            $this->admin,
            AdminActionService::ACTION_PAGE_CREATE,
            'page',
            7,
            str_repeat('Я', 400),
        );

        self::assertNotNull($entry);
        self::assertSame(255, mb_strlen((string) $entry->label));
        self::assertStringEndsWith('…', (string) $entry->label);
    }

    public function testRecordFailureDoesNotBreakOperation(): void
    {
        $this->capsule->getConnection()->getSchemaBuilder()->drop('admin_actions');

        $entry = $this->service->record(
            $this->admin,
            AdminActionService::ACTION_ARTICLE_CREATE,
            'article',
            10,
            'Статья',
        );

        self::assertNull($entry);
    }

    public function testPaginateOrdersByNewestFiltersAndClampsPerPage(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->service->record($this->editor, AdminActionService::ACTION_ARTICLE_UPDATE, 'article', $i, 'Статья ' . $i);
        }

        for ($i = 1; $i <= 5; $i++) {
            $this->service->record($this->admin, AdminActionService::ACTION_USER_CREATE, 'user', $i, 'Пользователь ' . $i);
        }

        $first = $this->service->paginate(1, 10);
        self::assertSame(35, $first->total);
        self::assertCount(10, $first->items);
        self::assertSame('Пользователь 5', $first->items->first()?->label);

        $fourth = $this->service->paginate(4, 10);
        self::assertCount(5, $fourth->items);

        $filtered = $this->service->paginate(1, 10, AdminActionService::ACTION_USER_CREATE);
        self::assertSame(5, $filtered->total);
        self::assertCount(5, $filtered->items);
        self::assertSame(AdminActionService::ACTION_USER_CREATE, $filtered->items->first()?->action);

        $clamped = $this->service->paginate(1, 1000);
        self::assertSame(100, $clamped->perPage);
    }

    public function testDescribeLabelsAndEntityNames(): void
    {
        self::assertSame('Обновление статьи', AdminActionService::describe(AdminActionService::ACTION_ARTICLE_UPDATE));
        self::assertSame('custom.action', AdminActionService::describe('custom.action'));
        self::assertSame('Статья', AdminActionService::describeEntity('article'));
        self::assertSame('custom', AdminActionService::describeEntity('custom'));
        self::assertSame('', AdminActionService::describeEntity(null));
        self::assertContains(AdminActionService::ACTION_ARTICLE_UPDATE, AdminActionService::actionKeys());
        self::assertContains(AdminActionService::ACTION_AUTH_LOGIN, AdminActionService::actionKeys());
    }

    public function testAuditPageShowsEntriesAndPagination(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->service->record($this->editor, AdminActionService::ACTION_USER_CREATE, 'user', $i, 'Запись-' . $i);
        }

        for ($i = 6; $i <= 35; $i++) {
            $this->service->record($this->admin, AdminActionService::ACTION_ARTICLE_UPDATE, 'article', $i, 'Запись-' . $i);
        }

        $_SESSION['auth_user_id'] = (int) $this->admin->id;
        $response = $this->auditRequest(['page' => '2']);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Журнал действий', $body);
        self::assertStringContainsString('35 записей', $body);
        self::assertStringContainsString('Запись-1', $body);
        self::assertStringContainsString('Запись-5', $body);
        self::assertStringNotContainsString('Запись-6', $body);
        self::assertStringNotContainsString('Запись-35', $body);
        self::assertStringContainsString('Пользователь #', $body);
        self::assertStringContainsString('Создание пользователя', $body);
        self::assertStringContainsString('203.0.113.9', $body);
        self::assertStringContainsString('editor@example.com', $body);
        self::assertStringContainsString('href="/admin/audit?page=1"', $body);
    }

    public function testAuditPageFiltersByAction(): void
    {
        $this->service->record($this->editor, AdminActionService::ACTION_USER_CREATE, 'user', 1, 'Фильтр-редактор');
        $this->service->record($this->editor, AdminActionService::ACTION_ARTICLE_UPDATE, 'article', 2, 'Фильтр-статья');

        $_SESSION['auth_user_id'] = (int) $this->admin->id;
        $response = $this->auditRequest(['action' => AdminActionService::ACTION_USER_CREATE]);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('1 записей', $body);
        self::assertStringContainsString('Фильтр-редактор', $body);
        self::assertStringNotContainsString('Фильтр-статья', $body);
        self::assertStringContainsString('value="user.create" selected', $body);
        self::assertStringContainsString('Сбросить', $body);
    }

    private function auditRequest(array $query): \Psr\Http\Message\ResponseInterface
    {
        $session = new Session();
        $auth = new AuthService(
            $session,
            $this->userRepository,
            new LoginThrottle($this->throttleDir),
        );
        $flash = new Flash($session);
        $controller = new AuditController(
            $auth,
            $flash,
            $this->frontView($flash),
            $this->service,
            new PaginationPresenter(),
        );

        return $controller->index(new ServerRequest(
            method: 'GET',
            uri: '/admin/audit',
            queryParams: $query,
        ));
    }

    private function makeUser(string $name, string $email, UserRole $role): User
    {
        $user = new User();
        $user->name = $name;
        $user->email = $email;
        $user->password_hash = password_hash('St9#rTz2mQx7', PASSWORD_DEFAULT);
        $user->role = $role;
        $this->userRepository->save($user);

        return $user;
    }

    private function frontView(Flash $flash): FrontView
    {
        $siteConfig = require dirname(__DIR__) . '/config/site.php';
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
        $twig->addGlobal('footer_pages', []);
        $twig->addGlobal('footer_links', []);
        $twig->addGlobal('admin_nav', $siteConfig['admin_nav']);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', 'token');
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('flash', $flash);
        $twig->addGlobal('current_user', [
            'name' => 'Администратор',
            'role' => 'Администратор',
            'avatar' => 'assets/images/avatar-admin.png',
        ]);

        return new FrontView($twig);
    }
}
