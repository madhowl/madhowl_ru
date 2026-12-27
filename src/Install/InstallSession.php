<?php

declare(strict_types=1);

namespace App\Install;

use App\Core\RequestContext;

/**
 * Отдельная сессия установщика с CSRF-токеном.
 *
 * Не пересекается с сессией приложения, поэтому мастер можно
 * пройти до создания администратора.
 */
final class InstallSession
{
    private const string NAME = 'mvc_install';
    private const string CSRF_KEY = 'install_csrf';
    private const string STATE_KEY = 'install_state';
    private const string AUTHORIZED_KEY = 'install_authorized';

    private bool $started = false;

    public function start(): void
    {
        if ($this->started || PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $secure = RequestContext::isHttps();

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name(self::NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        $this->started = true;
    }

    public function csrfToken(): string
    {
        $token = $_SESSION[self::CSRF_KEY] ?? null;

        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $_SESSION[self::CSRF_KEY] = $token;
        }

        return $token;
    }

    public function validateCsrf(mixed $token): bool
    {
        $expected = $_SESSION[self::CSRF_KEY] ?? null;

        return is_string($expected)
            && is_string($token)
            && $token !== ''
            && hash_equals($expected, $token);
    }

    public function isAuthorized(): bool
    {
        return ($_SESSION[self::AUTHORIZED_KEY] ?? false) === true;
    }

    public function authorize(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION[self::AUTHORIZED_KEY] = true;
        $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $state = $_SESSION[self::STATE_KEY] ?? [];

        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function putState(array $state): void
    {
        $_SESSION[self::STATE_KEY] = $state;
    }

    public function forgetState(): void
    {
        unset($_SESSION[self::STATE_KEY]);
    }

    public function clear(): void
    {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        $this->started = false;
    }
}
