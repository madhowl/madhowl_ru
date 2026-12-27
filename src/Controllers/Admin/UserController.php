<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\UserService;
use App\Views\FrontView;
use DomainException;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class UserController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly UserService $userService,
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(): ResponseInterface
    {
        $currentUser = $this->currentUser();

        return $this->adminView('pages/admin/users/index.html.twig', [
            'active_nav' => 'users',
            'page_title' => 'Авторы',
            'page_subtitle' => 'Пользователи и доступ в админку',
            'authors' => $this->userService->authorsForAdmin((int) $currentUser->id),
            'current_user_id' => (int) $currentUser->id,
        ]);
    }

    public function create(): ResponseInterface
    {
        return $this->formView(null, [], $this->emptyForm());
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, null);

        if ($errors !== []) {
            return $this->formView(null, $errors, $form);
        }

        $created = $this->userService->create(
            (string) $form['name'],
            (string) $form['email'],
            (string) $form['password'],
            UserRole::from((string) $form['role']),
        );
        $this->logAction(
            AdminActionService::ACTION_USER_CREATE,
            'user',
            (int) $created->id,
            sprintf('%s (%s)', (string) $created->name, $created->roleLabel()),
        );

        $this->flash->add('success', 'Автор создан.');

        return $this->redirect('/admin/users');
    }

    public function edit(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $user = $this->findUser((int) ($args['id'] ?? 0));

        return $this->formView($user, [], $this->userToForm($user));
    }

    public function update(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $user = $this->findUser((int) ($args['id'] ?? 0));
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, $user);

        if ($errors !== []) {
            return $this->formView($user, $errors, $form);
        }

        $password = (string) $form['password'];
        $role = UserRole::from((string) $form['role']);

        try {
            $this->userService->update(
                $user,
                (string) $form['name'],
                (string) $form['email'],
                $password !== '' ? $password : null,
                $role,
            );
        } catch (DomainException $exception) {
            return $this->formView($user, [$exception->getMessage()], $form);
        }

        $this->logAction(
            AdminActionService::ACTION_USER_UPDATE,
            'user',
            (int) $user->id,
            sprintf('%s (%s)', (string) $user->name, $user->roleLabel()),
        );

        $this->flash->add('success', 'Автор обновлён.');

        return $this->redirect('/admin/users');
    }

    public function destroy(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $currentUser = $this->currentUser();
        $user = $this->findUser((int) ($args['id'] ?? 0));

        try {
            $userId = (int) $user->id;
            $userName = (string) $user->name;
            $this->userService->delete((int) $currentUser->id, $user);
            $this->logAction(AdminActionService::ACTION_USER_DELETE, 'user', $userId, $userName);
            $this->flash->add('success', 'Автор удалён.');
        } catch (DomainException $exception) {
            $this->flash->add('error', $exception->getMessage());
        }

        return $this->redirect('/admin/users');
    }

    private function currentUser(): User
    {
        $user = $this->authService->user();

        if ($user === null) {
            throw new NotFoundException('Пользователь не найден.');
        }

        return $user;
    }

    private function findUser(int $id): User
    {
        $user = $this->userService->findById($id);

        if ($user === null) {
            throw new NotFoundException('Пользователь не найден.');
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    private function formInput(array $body): array
    {
        $field = static fn(string $name): string => is_string($body[$name] ?? null) ? trim($body[$name]) : '';
        $secret = static fn(string $name): string => is_string($body[$name] ?? null) ? $body[$name] : '';

        return [
            'name' => $field('name'),
            'email' => $field('email'),
            'password' => $secret('password'),
            'password_confirmation' => $secret('password_confirmation'),
            'role' => $field('role'),
        ];
    }

    /**
     * @param array<string, string> $form
     * @return list<string>
     */
    private function validate(array &$form, ?User $user): array
    {
        $errors = [];
        $name = $form['name'];

        if ($name === '') {
            $errors[] = 'Укажите имя автора.';
        } elseif (mb_strlen($name) > 255) {
            $errors[] = 'Имя не должно превышать 255 символов.';
        }

        $email = $this->userService->normalizeEmail($form['email']);
        $form['email'] = $email;

        if ($email === '') {
            $errors[] = 'Укажите email.';
        } elseif (mb_strlen($email) > 255) {
            $errors[] = 'Email не должен превышать 255 символов.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Укажите корректный email.';
        } elseif ($this->userService->emailExists($email, $user !== null ? (int) $user->id : null)) {
            $errors[] = 'Пользователь с таким email уже существует.';
        }

        $roleValue = $form['role'];

        if ($roleValue === '') {
            $defaultRole = $user !== null && $user->role instanceof UserRole ? $user->role : UserRole::Editor;
            $form['role'] = $defaultRole->value;
        } elseif (UserRole::tryFrom($roleValue) === null) {
            $errors[] = 'Выберите корректную роль пользователя.';
        }

        $password = $form['password'];

        if ($user === null && $password === '') {
            $errors[] = 'Укажите пароль.';
        } elseif ($password === '' && $form['password_confirmation'] !== '') {
            $errors[] = 'Пароли не совпадают.';
        }

        if ($password !== '') {
            if ($password !== $form['password_confirmation']) {
                $errors[] = 'Пароли не совпадают.';
            }

            $policyEmail = $email !== '' ? $email : ($user !== null ? (string) $user->email : '');
            $policyName = $name !== '' ? $name : ($user !== null ? (string) $user->name : '');

            foreach ($this->userService->passwordErrors($password, $policyEmail, $policyName) as $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function emptyForm(): array
    {
        return [
            'name' => '',
            'email' => '',
            'password' => '',
            'password_confirmation' => '',
            'role' => UserRole::Editor->value,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function userToForm(User $user): array
    {
        return [
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'password' => '',
            'password_confirmation' => '',
            'role' => ($user->role instanceof UserRole ? $user->role : UserRole::from((string) $user->role))->value,
        ];
    }

    /**
     * @param list<string> $errors
     * @param array<string, string> $form
     */
    private function formView(?User $user, array $errors, array $form): ResponseInterface
    {
        return $this->adminView('pages/admin/users/form.html.twig', [
            'active_nav' => 'users',
            'page_title' => $user === null ? 'Новый автор' : 'Редактирование автора',
            'page_subtitle' => $user === null ? 'Создание пользователя админки' : (string) $user->name,
            'user' => $user,
            'form' => $form,
            'errors' => $errors,
            'role_options' => UserRole::options(),
        ]);
    }
}
