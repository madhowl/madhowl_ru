<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\LoginThrottle;
use App\Core\RequestContext;
use App\Core\Session;
use App\Models\User;
use App\Repositories\UserRepository;

final class AuthService
{
    private const string SESSION_KEY = 'auth_user_id';
    private const string ATTEMPTS_KEY = 'login_attempts';
    private const int MAX_ATTEMPTS = 5;
    private const int LOCK_SECONDS = 900;

    private ?User $user = null;
    private bool $resolved = false;

    public function __construct(
        private readonly Session $session,
        private readonly UserRepository $userRepository,
        private readonly LoginThrottle $loginThrottle,
    ) {}

    public function user(): ?User
    {
        if ($this->resolved) {
            return $this->user;
        }

        $this->resolved = true;
        $id = $this->session->get(self::SESSION_KEY);

        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return null;
        }

        $user = $this->userRepository->findById((int) $id);

        if ($user === null) {
            $this->session->forget(self::SESSION_KEY);
        }

        $this->user = $user;

        return $user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function isAdmin(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function attempt(string $email, string $password): bool
    {
        $email = strtolower(trim($email));
        $ip = RequestContext::clientIp();

        if ($this->isLocked($email)) {
            return false;
        }

        $user = $this->userRepository->findByEmail($email);

        if ($user === null || !password_verify($password, $user->password_hash)) {
            $this->recordFailure();
            $this->loginThrottle->recordFailure($email, $ip);

            return false;
        }

        if (password_needs_rehash($user->password_hash, PASSWORD_DEFAULT)) {
            $user->password_hash = password_hash($password, PASSWORD_DEFAULT);
            $this->userRepository->save($user);
        }

        $this->loginThrottle->clear($email, $ip);
        $this->login($user);

        return true;
    }

    public function login(User $user): void
    {
        $this->session->regenerate();
        $this->session->forget(self::ATTEMPTS_KEY);
        $this->session->put(self::SESSION_KEY, (int) $user->id);
        $this->user = $user;
        $this->resolved = true;
    }

    public function logout(): void
    {
        $this->session->forget(self::SESSION_KEY);
        $this->session->forget(self::ATTEMPTS_KEY);
        $this->session->regenerate();
        $this->user = null;
        $this->resolved = true;
    }

    public function isLocked(?string $email = null): bool
    {
        $attempts = $this->recentSessionAttempts();

        if (count($attempts) >= self::MAX_ATTEMPTS) {
            return true;
        }

        return $this->loginThrottle->isBlocked((string) $email, RequestContext::clientIp());
    }

    public function retryAfter(?string $email = null): int
    {
        $retryAfter = 0;
        $attempts = $this->recentSessionAttempts();

        if (count($attempts) >= self::MAX_ATTEMPTS) {
            $retryAfter = max(1, $attempts[0] + self::LOCK_SECONDS - time());
        }

        return max($retryAfter, $this->loginThrottle->retryAfter((string) $email, RequestContext::clientIp()));
    }

    /**
     * @return list<int>
     */
    private function recentSessionAttempts(): array
    {
        $attempts = $this->session->get(self::ATTEMPTS_KEY, []);

        if (!is_array($attempts)) {
            return [];
        }

        $attempts = array_values(array_filter(
            $attempts,
            static fn(mixed $timestamp): bool => is_int($timestamp)
                && $timestamp > time() - self::LOCK_SECONDS
        ));

        $this->session->put(self::ATTEMPTS_KEY, $attempts);

        return $attempts;
    }

    private function recordFailure(): void
    {
        $attempts = $this->session->get(self::ATTEMPTS_KEY, []);

        if (!is_array($attempts)) {
            $attempts = [];
        }

        $attempts[] = time();
        $this->session->put(self::ATTEMPTS_KEY, $attempts);
    }
}
