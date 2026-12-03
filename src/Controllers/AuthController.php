<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Flash;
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

        if ($email === '' || $password === '') {
            $errors[] = 'Заполните email и пароль.';
        } elseif ($this->authService->isLocked()) {
            $errors[] = 'Слишком много попыток входа. Попробуйте снова через 15 минут.';
        } elseif (!$this->authService->attempt($email, $password)) {
            $errors[] = 'Неверный email или пароль.';
        } else {
            return $this->redirect($redirect);
        }

        return $this->responseWrapper($this->frontView->render('pages/login.html.twig', [
            'errors' => $errors,
            'email' => $email,
            'redirect' => $redirect,
        ]), 422);
    }

    public function logout(): ResponseInterface
    {
        $this->authService->logout();
        $this->flash->add('success', 'Вы вышли из аккаунта.');

        return $this->redirect('/login');
    }

    private function safeRedirect(mixed $redirect): string
    {
        if (!is_string($redirect) || !str_starts_with($redirect, '/') || str_starts_with($redirect, '//')) {
            return '/admin';
        }

        return $redirect;
    }
}
