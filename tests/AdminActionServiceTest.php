<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\AuditController;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Pagination\PaginationPresenter;
use App\Core\Schema;
use App\Core\Session;
use App\Filters\AuditLogFilter;
use App\Models\AdminAction;
use App\Models\User;
use App\Models\UserRole;
use App\Repositories\AdminActionRepository;
use App\Repositories\UserRepository;
use App\Services\AdminActionService;
use App\Services\AuthService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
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

    public function testAuditFilterParsesValidatesAndSwapsDates(): void
    {
        $filter = AuditLogFilter::fromQuery([
            'action' => ' article.update ',
            'user' => '  editor@example.com ',
            'entity_type' => ' article ',
            'date_from' => '2026-12-10',
            'date_to' => '2026-12-01',
        ]);

        self::assertSame('article.update', $filter->action);
        self::assertSame('editor@example.com', $filter->user);
        self::assertSame('article', $filter->entityType);
        self::assertSame('2026-12-01', $filter->dateFrom?->format('Y-m-d'));
        self::assertSame('2026-12-10', $filter->dateTo?->format('Y-m-d'));
        self::assertTrue($filter->hasFilters());
        self::assertSame([
            'action' => 'article.update',
            'user' => 'editor@example.com',
            'entity_type' => 'article',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-10',
        ], $filter->toQuery());

        $empty = AuditLogFilter::fromQuery([
            'action' => ' ',
            'user' => '',
            'entity_type' => '',
            'date_from' => 'not-a-date',
            'date_to' => '2026-02-31',
        ]);

        self::assertNull($empty->action);
        self::assertNull($empty->entityType);
        self::assertNull($empty->dateFrom);
        self::assertNull($empty->dateTo);
        self::assertFalse($empty->hasFilters());
        self::assertSame([], $empty->toQuery());
    }

    public function testAuditPaginateFiltersByUserEntityActionAndDateRange(): void
    {
        $this->recordAt(
            $this->editor,
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            1,
            'E-article-old',
            Carbon::parse('2026-12-10 10:00:00'),
        );
        $this->recordAt(
            $this->editor,
            AdminActionService::ACTION_USER_CREATE,
            'user',
            2,
            'E-user-mid',
            Carbon::parse('2026-12-15 10:00:00'),
        );
        $this->recordAt(
            $this->admin,
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            3,
            'A-article-mid',
            Carbon::parse('2026-12-12 10:00:00'),
        );
        $this->recordAt(
            $this->admin,
            AdminActionService::ACTION_BOOK_PUBLISH,
            'book',
            4,
            'A-book-new',
            Carbon::parse('2026-12-20 10:00:00'),
        );

        $byEditorAndArticle = $this->service->paginate(1, 10, null, AuditLogFilter::fromQuery([
            'user' => 'editor',
            'entity_type' => 'article',
        ]));
        self::assertSame(1, $byEditorAndArticle->total);
        self::assertSame('E-article-old', $byEditorAndArticle->items->first()?->label);

        $byEmailAndRange = $this->service->paginate(1, 10, null, AuditLogFilter::fromQuery([
            'user' => 'example.com',
            'date_from' => '2026-12-11',
            'date_to' => '2026-12-16',
        ]));
        self::assertSame(2, $byEmailAndRange->total);
        self::assertSame(
            ['E-user-mid', 'A-article-mid'],
            $byEmailAndRange->items->pluck('label')->all(),
        );

        $byActionAndEnd = $this->service->paginate(1, 10, null, AuditLogFilter::fromQuery([
            'action' => AdminActionService::ACTION_ARTICLE_UPDATE,
            'date_to' => '2026-12-11',
        ]));
        self::assertSame(1, $byActionAndEnd->total);
        self::assertSame('E-article-old', $byActionAndEnd->items->first()?->label);
    }

    public function testAuditPageShowsExtendedFiltersPaginationAndExportLink(): void
    {
        for ($i = 1; $i <= 31; $i++) {
            $this->recordAt(
                $this->editor,
                AdminActionService::ACTION_ARTICLE_UPDATE,
                'article',
                $i,
                'Фильтр-статья-' . $i,
                Carbon::parse('2026-12-10 10:00:00')->addMinutes($i),
            );
        }

        $this->recordAt(
            $this->admin,
            AdminActionService::ACTION_USER_CREATE,
            'user',
            99,
            'Не в фильтре',
            Carbon::parse('2026-12-15 10:00:00'),
        );

        $_SESSION['auth_user_id'] = (int) $this->admin->id;
        $response = $this->auditRequest([
            'page' => '2',
            'user' => 'editor',
            'entity_type' => 'article',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('31 записей', $body);
        self::assertStringContainsString('Фильтр-статья-1', $body);
        self::assertStringNotContainsString('Не в фильтре', $body);
        self::assertStringContainsString('name="user" value="editor"', $body);
        self::assertStringContainsString('value="article" selected', $body);
        self::assertStringContainsString('name="date_from" value="2026-12-01"', $body);
        self::assertStringContainsString('name="date_to" value="2026-12-31"', $body);
        self::assertStringContainsString('Сбросить', $body);
        self::assertStringContainsString('Экспорт CSV', $body);
        self::assertStringContainsString('href="/admin/audit/export?user=editor&amp;entity_type=article&amp;date_from=2026-12-01&amp;date_to=2026-12-31"', $body);
        self::assertStringContainsString(
            'href="/admin/audit?user=editor&amp;entity_type=article&amp;date_from=2026-12-01&amp;date_to=2026-12-31&amp;page=1"',
            $body,
        );
    }

    public function testAuditExportReturnsFilteredSafeCsv(): void
    {
        $this->recordAt(
            $this->editor,
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            7,
            '=SUM(1,1)',
            Carbon::parse('2026-12-10 10:00:00'),
        );
        $this->recordAt(
            $this->admin,
            AdminActionService::ACTION_USER_CREATE,
            'user',
            8,
            'Другой пользователь',
            Carbon::parse('2026-12-11 10:00:00'),
        );

        $_SESSION['auth_user_id'] = (int) $this->admin->id;
        $response = $this->auditExportRequest([
            'action' => AdminActionService::ACTION_ARTICLE_UPDATE,
            'user' => 'editor',
        ]);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/csv; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertMatchesRegularExpression(
            '/^attachment; filename="audit-\d{8}-\d{6}\.csv"$/',
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertStringStartsWith("\xEF\xBB\xBFID,Дата,Пользователь,Email,Действие", $body);
        self::assertStringContainsString('"Обновление статьи",article.update,Статья,article,7,"\'=SUM(1,1)",203.0.113.9', $body);
        self::assertStringNotContainsString('user.create', $body);
        self::assertStringNotContainsString('admin@example.com', $body);
    }

    public function testCleanupMethodsCountAndDeleteOnlyOlderEntries(): void
    {
        $cutoff = Carbon::parse('2026-12-01 00:00:00');
        $this->recordAt(
            $this->editor,
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            1,
            'Старая',
            Carbon::parse('2026-11-30 23:59:59'),
        );
        $this->recordAt(
            $this->editor,
            AdminActionService::ACTION_ARTICLE_UPDATE,
            'article',
            2,
            'Граница',
            $cutoff,
        );

        self::assertSame(1, $this->service->countOlderThan($cutoff));
        self::assertSame(1, $this->service->deleteOlderThan($cutoff));
        self::assertSame(0, $this->service->countOlderThan($cutoff));
        self::assertSame(['Граница'], AdminAction::query()->pluck('label')->all());
    }

    private function recordAt(
        User $actor,
        string $action,
        ?string $entityType,
        ?int $entityId,
        string $label,
        Carbon $createdAt,
    ): AdminAction {
        $entry = $this->service->record($actor, $action, $entityType, $entityId, $label);
        self::assertInstanceOf(AdminAction::class, $entry);

        $entry->created_at = $createdAt;
        $entry->updated_at = $createdAt;
        $entry->save();

        return $entry;
    }

    private function auditController(): AuditController
    {
        $session = new Session();
        $auth = new AuthService(
            $session,
            $this->userRepository,
            new LoginThrottle($this->throttleDir),
        );
        $flash = new Flash($session);

        return new AuditController(
            $auth,
            $flash,
            $this->frontView($flash),
            $this->service,
            new PaginationPresenter(),
        );
    }

    private function auditRequest(array $query): \Psr\Http\Message\ResponseInterface
    {
        return $this->auditController()->index(new ServerRequest(
            method: 'GET',
            uri: '/admin/audit',
            queryParams: $query,
        ));
    }

    private function auditExportRequest(array $query): \Psr\Http\Message\ResponseInterface
    {
        return $this->auditController()->export(new ServerRequest(
            method: 'GET',
            uri: '/admin/audit/export',
            queryParams: $query,
        ));
    }

    public function testRecentReturnsLatestActionsAndFiltersByActor(): void
    {
        $first = $this->service->record($this->admin, AdminActionService::ACTION_ARTICLE_PUBLISH, 'article', 1, 'Первое');
        $second = $this->service->record($this->editor, AdminActionService::ACTION_ARTICLE_CREATE, 'article', 2, 'Второе');
        $third = $this->service->record($this->admin, AdminActionService::ACTION_BOOK_UPDATE, 'book', 3, 'Третье');

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotNull($third);

        $all = $this->service->recent(2);
        self::assertSame([$third->id, $second->id], $all->pluck('id')->all());

        $editorOnly = $this->service->recent(10, (int) $this->editor->id);
        self::assertSame([$second->id], $editorOnly->pluck('id')->all());

        $adminOnly = $this->service->recent(10, (int) $this->admin->id);
        self::assertSame([$third->id, $first->id], $adminOnly->pluck('id')->all());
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
