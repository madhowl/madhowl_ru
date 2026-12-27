<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Models\User;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\UserService;
use App\Views\FrontView;
use DomainException;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ProfileController extends AbstractAdminController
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

    public function edit(): ResponseInterface
    {
        $user = $this->currentUser();

        return $this->formView($user, [], $this->userToForm($user));
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->currentUser();
        $form = $this->formInput($this->body($request));
        $errors = $this->validate($form, $user);

        if ($errors !== []) {
            return $this->formView($user, $errors, $form);
        }

        $newPassword = (string) $form['password'];

        try {
            $passwordChanged = $this->userService->updateProfile(
                $user,
                (string) $form['name'],
                (string) $form['email'],
                (string) $form['current_password'],
                $newPassword !== '' ? $newPassword : null,
            );
        } catch (DomainException $exception) {
            return $this->formView($user, [$exception->getMessage()], $form);
        }

        $this->logAction(
            AdminActionService::ACTION_PROFILE_UPDATE,
            'user',
            (int) $user->id,
            (string) $user->name,
        );

        $this->flash->add(
            'success',
            $passwordChanged ? 'Профиль сохранён, пароль изменён.' : 'Профиль сохранён.'
        );

        return $this->redirect('/admin/profile');
    }

    private function currentUser(): User
    {
        $user = $this->authService->user();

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
            'current_password' => $secret('current_password'),
            'password' => $secret('password'),
            'password_confirmation' => $secret('password_confirmation'),
        ];
    }

    /**
     * @param array<string, string> $form
     * @return list<string>
     */
    private function validate(array &$form, User $user): array
    {
        $errors = [];
        $name = $form['name'];

        if ($name === '') {
            $errors[] = 'Укажите имя.';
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
        } elseif ($this->userService->emailExists($email, (int) $user->id)) {
            $errors[] = 'Пользователь с таким email уже существует.';
        }

        $password = $form['password'];

        if ($password !== '') {
            if ($form['current_password'] === '') {
                $errors[] = 'Укажите текущий пароль.';
            } elseif (!$this->userService->verifyPassword($user, $form['current_password'])) {
                $errors[] = 'Текущий пароль указан неверно.';
            }

            if ($password !== $form['password_confirmation']) {
                $errors[] = 'Новый пароль и подтверждение не совпадают.';
            }

            $policyEmail = $email !== '' ? $email : (string) $user->email;
            $policyName = $name !== '' ? $name : (string) $user->name;

            foreach ($this->userService->passwordErrors($password, $policyEmail, $policyName) as $error) {
                $errors[] = $error;
            }
        } elseif ($form['password_confirmation'] !== '') {
            $errors[] = 'Заполните новый пароль или очистите подтверждение.';
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    private function userToForm(User $user): array
    {
        return [
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'current_password' => '',
            'password' => '',
            'password_confirmation' => '',
        ];
    }

    /**
     * @param list<string> $errors
     * @param array<string, string> $form
     */
    private function formView(User $user, array $errors, array $form): ResponseInterface
    {
        return $this->adminView('pages/admin/profile.html.twig', [
            'active_nav' => 'profile',
            'page_title' => 'Профиль',
            'page_subtitle' => 'Личные данные и смена пароля',
            'profile_user' => $user,
            'member_since' => $user->created_at?->format('d.m.Y') ?? '—',
            'stats' => $this->userService->contentCounts($user),
            'form' => $form,
            'errors' => $errors,
        ]);
    }
}
