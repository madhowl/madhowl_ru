<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\ProfileController;
use App\Controllers\Admin\UserController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\AdminAction;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\UserRole;
use App\Repositories\AdminActionRepository;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\UserRepository;
use App\Security\PasswordPolicy;
use App\Services\AdminActionService;
use App\Services\AuthService;
use App\Services\UserService;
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

final class AdminUserHttpTest extends TestCase
{
    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private UserRepository $userRepository;
    private UserService $userService;
    private int $adminId;

    protected function setUp(): void
    {
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-user-throttle-' . bin2hex(random_bytes(6));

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
        $this->userService = new UserService(
            $this->userRepository,
            new ArticleRepository(),
            new BookRepository(),
            new PasswordPolicy(),
        );

        $admin = $this->userService->create('Администратор', 'admin@example.com', 'Vj7#mQ2pLx9a');
        $this->adminId = (int) $admin->id;

        $this->session = new Session();
        $this->csrf = new Csrf($this->session);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->throttleDir);
        $_SESSION = [];
    }

    public function testProfilePageShowsCurrentUserDataAndStats(): void
    {
        $this->makeArticle($this->adminId, 'profile-article', 'Статья профиля');

        $response = $this->request(
            'GET',
            '/admin/profile',
            fn(AuthService $auth, Flash $flash, FrontView $view): ProfileController => new ProfileController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(ProfileController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit(),
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('action="/admin/profile"', $body);
        self::assertStringContainsString('href="/admin/profile"', $body);
        self::assertStringContainsString('value="Администратор"', $body);
        self::assertStringContainsString('value="admin@example.com"', $body);
        self::assertStringContainsString('статей: 1', $body);
        self::assertStringContainsString('книг: 0', $body);
    }

    public function testProfileUpdateChangesNameEmailAndPassword(): void
    {
        $response = $this->request(
            'POST',
            '/admin/profile',
            fn(AuthService $auth, Flash $flash, FrontView $view): ProfileController => new ProfileController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(ProfileController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            [
                'name' => '  Обновлённый автор  ',
                'email' => ' Admin.New@Example.COM ',
                'current_password' => 'Vj7#mQ2pLx9a',
                'password' => 'St9#rTz2mQx7',
                'password_confirmation' => 'St9#rTz2mQx7',
            ],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/profile', $response->getHeaderLine('Location'));

        $user = $this->userRepository->findById($this->adminId);
        self::assertSame('Обновлённый автор', $user?->name);
        self::assertSame('admin.new@example.com', $user?->email);
        self::assertTrue(password_verify('St9#rTz2mQx7', (string) $user?->password_hash));
        self::assertFalse(password_verify('Vj7#mQ2pLx9a', (string) $user?->password_hash));
        self::assertFlashContains('success', 'Профиль сохранён, пароль изменён.');
    }

    public function testProfileUpdateRejectsWrongPasswordInvalidDataAndDuplicateEmail(): void
    {
        $this->userService->create('Другой автор', 'other@example.com', 'St9#rTz2mQx7');
        $hashBefore = $this->userRepository->findById($this->adminId)?->password_hash;

        $wrongPassword = $this->request(
            'POST',
            '/admin/profile',
            fn(AuthService $auth, Flash $flash, FrontView $view): ProfileController => new ProfileController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(ProfileController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            [
                'name' => 'Администратор',
                'email' => 'admin@example.com',
                'current_password' => 'wrong-password',
                'password' => 'St9#rTz2mQx7',
                'password_confirmation' => 'St9#rTz2mQx7',
            ],
        );
        self::assertSame(200, $wrongPassword->getStatusCode());
        self::assertStringContainsString('Текущий пароль указан неверно.', (string) $wrongPassword->getBody());
        self::assertSame($hashBefore, $this->userRepository->findById($this->adminId)?->password_hash);

        $duplicate = $this->request(
            'POST',
            '/admin/profile',
            fn(AuthService $auth, Flash $flash, FrontView $view): ProfileController => new ProfileController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(ProfileController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            [
                'name' => 'Администратор',
                'email' => 'OTHER@example.com',
                'current_password' => '',
                'password' => '',
                'password_confirmation' => '',
            ],
        );
        self::assertSame(200, $duplicate->getStatusCode());
        self::assertStringContainsString('Пользователь с таким email уже существует.', (string) $duplicate->getBody());

        $weak = $this->request(
            'POST',
            '/admin/profile',
            fn(AuthService $auth, Flash $flash, FrontView $view): ProfileController => new ProfileController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(ProfileController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            [
                'name' => '',
                'email' => 'not-an-email',
                'current_password' => 'Vj7#mQ2pLx9a',
                'password' => 'short',
                'password_confirmation' => 'different',
            ],
        );
        $weakBody = (string) $weak->getBody();
        self::assertSame(200, $weak->getStatusCode());
        self::assertStringContainsString('Укажите имя.', $weakBody);
        self::assertStringContainsString('Укажите корректный email.', $weakBody);
        self::assertStringContainsString('Новый пароль и подтверждение не совпадают.', $weakBody);
        self::assertStringContainsString('Пароль должен содержать не менее 12 символов.', $weakBody);

        $stored = $this->userRepository->findById($this->adminId);
        self::assertSame('Администратор', $stored?->name);
        self::assertSame('admin@example.com', $stored?->email);
        self::assertSame($hashBefore, $stored?->password_hash);
    }

    public function testProfilePostRequiresCsrfToken(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->request(
            'POST',
            '/admin/profile',
            fn(AuthService $auth, Flash $flash, FrontView $view): ProfileController => new ProfileController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(ProfileController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request),
            ['name' => 'Администратор', 'email' => 'admin@example.com'],
            false,
        );
    }

    public function testAuthorsIndexShowsContentCountsAndDeleteProtection(): void
    {
        $withContent = $this->userService->create('Автор с контентом', 'content@example.com', 'St9#rTz2mQx7');
        $empty = $this->userService->create('Свободный автор', 'empty@example.com', 'St9#rTz2mQx7');
        $this->makeArticle((int) $withContent->id, 'content-article', 'Статья автора');
        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $withContent->id,
            'title' => 'Удалённая книга',
            'slug' => 'deleted-book',
            'status' => BookStatus::Draft,
            'sort_order' => 0,
        ]);
        $book->delete();

        $response = $this->request(
            'GET',
            '/admin/users',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->index(),
        );
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Автор с контентом', $body);
        self::assertStringContainsString('content@example.com', $body);
        self::assertStringContainsString('Свободный автор', $body);
        self::assertStringContainsString('Это вы', $body);
        self::assertStringContainsString('Нельзя удалить собственный аккаунт.', $body);
        self::assertStringContainsString('Нельзя удалить автора с материалами (статей: 1, книг: 1).', $body);
        self::assertStringNotContainsString('action="/admin/users/' . $withContent->id . '/delete"', $body);
        self::assertStringContainsString('action="/admin/users/' . $empty->id . '/delete"', $body);
    }

    public function testCreateAuthorNormalizesEmailAndHashesPassword(): void
    {
        $response = $this->request(
            'POST',
            '/admin/users',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'name' => ' Новый автор ',
                'email' => ' Writer@Example.COM ',
                'password' => 'St9#rTz2mQx7',
                'password_confirmation' => 'St9#rTz2mQx7',
            ],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/users', $response->getHeaderLine('Location'));

        $author = $this->userRepository->findByEmail('writer@example.com');
        self::assertNotNull($author);
        self::assertSame('Новый автор', $author->name);
        self::assertSame('writer@example.com', $author->email);
        self::assertTrue(password_verify('St9#rTz2mQx7', $author->password_hash));
        self::assertFlashContains('success', 'Автор создан.');
    }

    public function testCreateAuthorValidationRejectsDuplicateEmailAndWeakPassword(): void
    {
        $duplicate = $this->request(
            'POST',
            '/admin/users',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'name' => 'Дубликат',
                'email' => 'ADMIN@example.com',
                'password' => 'St9#rTz2mQx7',
                'password_confirmation' => 'St9#rTz2mQx7',
            ],
        );
        self::assertSame(200, $duplicate->getStatusCode());
        self::assertStringContainsString('Пользователь с таким email уже существует.', (string) $duplicate->getBody());
        self::assertSame(1, $this->userRepository->countAll());

        $invalid = $this->request(
            'POST',
            '/admin/users',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'name' => '',
                'email' => 'bad-email',
                'password' => 'short',
                'password_confirmation' => 'other',
            ],
        );
        $body = (string) $invalid->getBody();
        self::assertSame(200, $invalid->getStatusCode());
        self::assertStringContainsString('Укажите имя автора.', $body);
        self::assertStringContainsString('Укажите корректный email.', $body);
        self::assertStringContainsString('Пароли не совпадают.', $body);
        self::assertStringContainsString('Пароль должен содержать не менее 12 символов.', $body);
        self::assertSame(1, $this->userRepository->countAll());
    }

    public function testEditAuthorKeepsPasswordWhenEmptyAndChangesItWhenProvided(): void
    {
        $author = $this->userService->create('Старое имя', 'old@example.com', 'St9#rTz2mQx7');
        $oldHash = $author->password_hash;

        $response = $this->request(
            'POST',
            '/admin/users/' . $author->id,
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $author->id]),
            [
                'name' => 'Новое имя',
                'email' => 'New@Example.com',
                'password' => '',
                'password_confirmation' => '',
            ],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin/users', $response->getHeaderLine('Location'));
        $updated = $this->userRepository->findById((int) $author->id);
        self::assertSame('Новое имя', $updated?->name);
        self::assertSame('new@example.com', $updated?->email);
        self::assertSame($oldHash, $updated?->password_hash);
        self::assertFlashContains('success', 'Автор обновлён.');

        $passwordResponse = $this->request(
            'POST',
            '/admin/users/' . $author->id,
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $author->id]),
            [
                'name' => 'Новое имя',
                'email' => 'new@example.com',
                'password' => 'Nw8$kPq3vRt5',
                'password_confirmation' => 'Nw8$kPq3vRt5',
            ],
        );
        self::assertSame(302, $passwordResponse->getStatusCode());
        $withPassword = $this->userRepository->findById((int) $author->id);
        self::assertTrue(password_verify('Nw8$kPq3vRt5', (string) $withPassword?->password_hash));
    }

    public function testDeleteAuthorRespectsSelfContentAndEmptyAuthorRules(): void
    {
        $this->request(
            'POST',
            '/admin/users/' . $this->adminId . '/delete',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $this->adminId]),
        );
        self::assertNotNull($this->userRepository->findById($this->adminId));
        self::assertFlashContains('error', 'Нельзя удалить собственный аккаунт.');

        $contentAuthor = $this->userService->create('Автор с материалами', 'content@example.com', 'St9#rTz2mQx7');
        $this->makeArticle((int) $contentAuthor->id, 'author-article', 'Статья автора');

        $blocked = $this->request(
            'POST',
            '/admin/users/' . $contentAuthor->id . '/delete',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $contentAuthor->id]),
        );

        self::assertSame(302, $blocked->getStatusCode());
        self::assertSame('/admin/users', $blocked->getHeaderLine('Location'));
        self::assertNotNull($this->userRepository->findById((int) $contentAuthor->id));
        self::assertFlashContains('error', 'Нельзя удалить автора с материалами');

        $emptyAuthor = $this->userService->create('Свободный автор', 'empty@example.com', 'St9#rTz2mQx7');

        $deleted = $this->request(
            'POST',
            '/admin/users/' . $emptyAuthor->id . '/delete',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $emptyAuthor->id]),
        );

        self::assertSame(302, $deleted->getStatusCode());
        self::assertNull($this->userRepository->findById((int) $emptyAuthor->id));
        self::assertFlashContains('success', 'Автор удалён.');
    }

    public function testUnknownAndMissingAuthorReturnsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->request(
            'GET',
            '/admin/users/999/edit',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => '999']),
        );
    }

    public function testEditAndCreateFormsRender(): void
    {
        $author = $this->userService->create('Автор формы', 'form@example.com', 'St9#rTz2mQx7');

        $create = $this->request(
            'GET',
            '/admin/users/create',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->create(),
        );
        self::assertSame(200, $create->getStatusCode());
        self::assertStringContainsString('action="/admin/users"', (string) $create->getBody());

        $edit = $this->request(
            'GET',
            '/admin/users/' . $author->id . '/edit',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->edit($request, ['id' => (string) $author->id]),
        );
        $editBody = (string) $edit->getBody();
        self::assertSame(200, $edit->getStatusCode());
        self::assertStringContainsString('action="/admin/users/' . $author->id . '"', $editBody);
        self::assertStringContainsString('value="Автор формы"', $editBody);
        self::assertStringContainsString('Оставьте поля пароля пустыми', $editBody);
    }


    public function testCreateFormAndUpdateSupportRolesAndProtectLastAdmin(): void
    {
        $adminActions = new AdminActionService(new AdminActionRepository());

        $createForm = $this->request(
            'GET',
            '/admin/users/create',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
                $adminActions,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->create(),
        );
        $formBody = (string) $createForm->getBody();
        self::assertStringContainsString('name="role"', $formBody);
        self::assertStringContainsString('value="admin"', $formBody);
        self::assertStringContainsString('value="editor" selected', $formBody);

        $created = $this->request(
            'POST',
            '/admin/users',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
                $adminActions,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->store($request),
            [
                'name' => 'Редактор сайта',
                'email' => 'editor@example.com',
                'password' => 'St9#rTz2mQx7',
                'password_confirmation' => 'St9#rTz2mQx7',
                'role' => 'editor',
            ],
        );
        self::assertSame(302, $created->getStatusCode());
        $editor = $this->userRepository->findByEmail('editor@example.com');
        self::assertSame(UserRole::Editor, $editor?->role);

        $log = AdminAction::query()->where('action', AdminActionService::ACTION_USER_CREATE)->first();
        self::assertNotNull($log);
        self::assertStringContainsString('Редактор сайта', (string) $log->label);
        self::assertStringContainsString('Редактор', (string) $log->label);
        self::assertStringNotContainsString('St9#rTz2mQx7', $log->toJson());

        $demoteLast = $this->request(
            'POST',
            '/admin/users/' . $this->adminId,
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
                $adminActions,
            ),
            fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $this->adminId]),
            [
                'name' => 'Администратор',
                'email' => 'admin@example.com',
                'password' => '',
                'password_confirmation' => '',
                'role' => 'editor',
            ],
        );
        self::assertSame(200, $demoteLast->getStatusCode());
        self::assertStringContainsString('Нельзя понизить последнего администратора.', (string) $demoteLast->getBody());
        self::assertTrue($this->userRepository->findById($this->adminId)?->isAdmin());

        $promoteEditor = $this->request(
            'POST',
            '/admin/users/' . $editor?->id,
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
                $adminActions,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $editor?->id]),
            [
                'name' => 'Редактор сайта',
                'email' => 'editor@example.com',
                'password' => '',
                'password_confirmation' => '',
                'role' => 'admin',
            ],
        );
        self::assertSame(302, $promoteEditor->getStatusCode());
        self::assertTrue($this->userRepository->findById((int) $editor?->id)?->isAdmin());
        self::assertSame(2, $this->userRepository->countAdmins());

        $demoteFirst = $this->request(
            'POST',
            '/admin/users/' . $this->adminId,
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
                $adminActions,
            ),
            fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->update($request, ['id' => (string) $this->adminId]),
            [
                'name' => 'Администратор',
                'email' => 'admin@example.com',
                'password' => '',
                'password_confirmation' => '',
                'role' => 'editor',
            ],
        );
        self::assertSame(302, $demoteFirst->getStatusCode());
        self::assertSame(UserRole::Editor, $this->userRepository->findById($this->adminId)?->role);

        $deleteLastAdmin = $this->request(
            'POST',
            '/admin/users/' . $editor?->id . '/delete',
            fn(AuthService $auth, Flash $flash, FrontView $view): UserController => new UserController(
                $auth,
                $flash,
                $view,
                $this->userService,
                $adminActions,
            ),
            static fn(UserController $controller, ServerRequestInterface $request): ResponseInterface => $controller->destroy($request, ['id' => (string) $editor?->id]),
        );
        self::assertSame(302, $deleteLastAdmin->getStatusCode());
        self::assertFlashContains('error', 'Нельзя удалить последнего администратора.');
        self::assertNotNull($this->userRepository->findById((int) $editor?->id));
    }

    private function makeArticle(int $authorId, string $slug, string $title): Article
    {
        return Article::query()->create([
            'author_id' => $authorId,
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Draft,
        ]);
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

    /**
     * @param callable(AuthService, Flash, FrontView): object $controllerFactory
     * @param callable(object, ServerRequestInterface): ResponseInterface $action
     * @param array<string, mixed> $body
     */
    private function request(
        string $method,
        string $uri,
        callable $controllerFactory,
        callable $action,
        array $body = [],
        bool $csrf = true,
    ): ResponseInterface {
        $_SESSION['auth_user_id'] = $this->adminId;

        $authService = new AuthService(
            $this->session,
            $this->userRepository,
            new LoginThrottle($this->throttleDir),
        );
        $flash = new Flash($this->session);
        $frontView = $this->frontView($flash);
        $controller = $controllerFactory($authService, $flash, $frontView);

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
