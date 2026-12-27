<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
use App\Security\RedirectValidator;
use App\Services\AdminActionService;
use App\Services\AuthService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AuthController extends AbstractController
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly Flash $flash,
        private readonly FrontView $frontView,
        private readonly RedirectValidator $redirectValidator,
        private readonly ?AdminActionService $adminActions = null,
    ) {}

    public function showLogin(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->authService->check()) {
            return $this->redirect('/admin');
        }

        $query = $request->getQueryParams();
        $redirect = $this->safeRedirect($query['redirect'] ?? null);

        return $this->responseWrapper($this->frontView->render('pages/login.html.twig', [
            'errors' => [],
            'email' => '',
            'redirect' => $redirect,
        ]));
    }

    public function login(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->authService->check()) {
            return $this->redirect('/admin');
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $email = is_string($body['email'] ?? null) ? trim($body['email']) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $redirect = $this->safeRedirect($body['redirect'] ?? $request->getQueryParams()['redirect'] ?? null);

        $errors = [];
        $status = 422;
        $retryAfter = 0;

        if ($email === '' || $password === '') {
            $errors[] = 'Заполните email и пароль.';
        } elseif ($this->authService->isLocked($email)) {
            $status = 429;
            $retryAfter = $this->authService->retryAfter($email);
            $minutes = max(1, (int) ceil($retryAfter / 60));
            $errors[] = "Слишком много попыток входа. Повторите через {$minutes} мин.";
        } elseif (!$this->authService->attempt($email, $password)) {
            $errors[] = 'Неверный email или пароль.';
        } else {
            $user = $this->authService->user();

            if ($user !== null) {
                $this->adminActions?->record(
                    $user,
                    AdminActionService::ACTION_AUTH_LOGIN,
                    'auth',
                    (int) $user->id,
                    (string) $user->name,
                );
            }

            return $this->redirect($redirect);
        }

        $response = $this->responseWrapper($this->frontView->render('pages/login.html.twig', [
            'errors' => $errors,
            'email' => $email,
            'redirect' => $redirect,
        ]), $status);

        if ($status === 429 && $retryAfter > 0) {
            $response = $response->withHeader('Retry-After', (string) $retryAfter);
        }

        return $response;
    }

    public function logout(): ResponseInterface
    {
        $user = $this->authService->user();

        if ($user !== null) {
            $this->adminActions?->record(
                $user,
                AdminActionService::ACTION_AUTH_LOGOUT,
                'auth',
                (int) $user->id,
                (string) $user->name,
            );
        }

        $this->authService->logout();
        $this->flash->add('success', 'Вы вышли из аккаунта.');

        return $this->redirect('/login');
    }

    private function safeRedirect(mixed $redirect): string
    {
        return $this->redirectValidator->validate($redirect);
    }
}
