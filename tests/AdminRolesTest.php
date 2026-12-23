<?php

declare(strict_types=1);

namespace Tests;

use App\Core\AdminNavigation;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AdminOnlyMiddleware;
use App\Models\User;
use App\Models\UserRole;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use League\Route\Http\Exception\ForbiddenException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AdminRolesTest extends TestCase
{
    private string $throttleDir;
    private UserRepository $userRepository;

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
        $_SESSION = [];
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-roles-throttle-' . bin2hex(random_bytes(6));
        $this->userRepository = new UserRepository();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];

        if (is_dir($this->throttleDir)) {
            foreach (glob($this->throttleDir . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->throttleDir);
        }
    }

    public function testUserRoleLabelsOptionsAndUserDefaults(): void
    {
        self::assertSame('Администратор', UserRole::Admin->label());
        self::assertSame('Редактор', UserRole::Editor->label());
        self::assertSame(
            ['admin' => 'Администратор', 'editor' => 'Редактор'],
            UserRole::options(),
        );

        $user = new User();
        $user->name = 'Новый пользователь';
        $user->email = 'new@example.com';
        $user->password_hash = password_hash('St9#rTz2mQx7', PASSWORD_DEFAULT);
        $this->userRepository->save($user);

        $stored = $this->userRepository->findById((int) $user->id);

        self::assertSame(UserRole::Admin, $stored?->role);
        self::assertTrue($stored?->isAdmin());
        self::assertSame('Администратор', $stored?->roleLabel());
    }

    public function testAdminOnlyMiddlewareAllowsAdmin(): void
    {
        $admin = $this->makeUser('Администратор', 'admin@example.com', UserRole::Admin);
        $_SESSION['auth_user_id'] = (int) $admin->id;

        $response = (new AdminOnlyMiddleware($this->authService()))->process(
            new ServerRequest(method: 'GET', uri: '/admin/users'),
            $this->handler(204),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertTrue($this->authService()->isAdmin());
    }

    public function testAdminOnlyMiddlewareBlocksEditorAndGuest(): void
    {
        $editor = $this->makeUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = (int) $editor->id;

        try {
            (new AdminOnlyMiddleware($this->authService()))->process(
                new ServerRequest(method: 'GET', uri: '/admin/users'),
                $this->handler(204),
            );
            self::fail('Ожидался запрет доступа для редактора.');
        } catch (ForbiddenException $exception) {
            self::assertSame(403, $exception->getStatusCode());
            self::assertSame('Недостаточно прав для доступа к разделу.', $exception->getMessage());
        }

        self::assertFalse($this->authService()->isAdmin());

        $_SESSION = [];

        $this->expectException(ForbiddenException::class);
        (new AdminOnlyMiddleware($this->authService()))->process(
            new ServerRequest(method: 'GET', uri: '/admin/system'),
            $this->handler(204),
        );
    }

    public function testAdminNavigationHidesAdminOnlySectionsForEditor(): void
    {
        $items = require dirname(__DIR__) . '/config/site.php';
        $adminNav = $items['admin_nav'];
        $admin = $this->makeUser('Администратор', 'admin@example.com', UserRole::Admin);
        $editor = $this->makeUser('Редактор', 'editor@example.com', UserRole::Editor);

        $visibleForAdmin = array_column(AdminNavigation::filter($adminNav, $admin), 'key');
        $visibleForEditor = array_column(AdminNavigation::filter($adminNav, $editor), 'key');
        $visibleForGuest = array_column(AdminNavigation::filter($adminNav, null), 'key');

        self::assertContains('audit', $visibleForAdmin);
        self::assertContains('users', $visibleForAdmin);
        self::assertContains('redirects', $visibleForAdmin);
        self::assertContains('settings', $visibleForAdmin);
        self::assertContains('system', $visibleForAdmin);

        foreach (['users', 'redirects', 'settings', 'system', 'audit'] as $adminOnly) {
            self::assertNotContains($adminOnly, $visibleForEditor);
            self::assertNotContains($adminOnly, $visibleForGuest);
            self::assertTrue(AdminNavigation::isAdminOnly($adminOnly));
        }

        foreach (['dashboard', 'articles', 'books', 'media', 'categories', 'tags', 'pages'] as $content) {
            self::assertContains($content, $visibleForEditor);
            self::assertFalse(AdminNavigation::isAdminOnly($content));
        }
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

    private function authService(): AuthService
    {
        return new AuthService(
            new Session(),
            $this->userRepository,
            new LoginThrottle($this->throttleDir),
        );
    }

    private function handler(int $status): RequestHandlerInterface
    {
        return new class ($status) implements RequestHandlerInterface {
            public function __construct(private readonly int $status) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus($this->status);
            }
        };
    }
}
