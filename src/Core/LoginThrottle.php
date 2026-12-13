<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

/**
 * Ограничивает количество неудачных попыток входа по паре email+IP и по IP.
 *
 * Данные хранятся в файлах внутри storage/cache/throttle и не зависят
 * от cookie сессии, поэтому сброс cookie не обходит лимит.
 */
final class LoginThrottle
{
    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $emailIpLimit = 5,
        private readonly int $ipLimit = 25,
        private readonly int $windowSeconds = 900,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
    }

    public function isBlocked(string $email, string $ip): bool
    {
        return $this->countAttempts($this->emailIpKey($email, $ip)) >= $this->emailIpLimit
            || $this->countAttempts($this->ipKey($ip)) >= $this->ipLimit;
    }

    public function retryAfter(string $email, string $ip): int
    {
        $now = $this->now();
        $oldest = null;

        foreach ([$this->emailIpKey($email, $ip), $this->ipKey($ip)] as $key) {
            $attempts = $this->readAttempts($key);

            if ($attempts === []) {
                continue;
            }

            $candidate = $attempts[0];
            $oldest = $oldest === null ? $candidate : min($oldest, $candidate);
        }

        if ($oldest === null) {
            return 0;
        }

        return max(1, $oldest + $this->windowSeconds - $now);
    }

    public function recordFailure(string $email, string $ip): void
    {
        foreach ([$this->emailIpKey($email, $ip), $this->ipKey($ip)] as $key) {
            $this->mutate($key, function (array $attempts): array {
                $attempts[] = $this->now();

                return array_slice($attempts, -100);
            });
        }
    }

    public function clear(string $email, string $ip): void
    {
        $path = $this->path($this->emailIpKey($email, $ip));

        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function countAttempts(string $key): int
    {
        return count($this->readAttempts($key));
    }

    /**
     * @return list<int>
     */
    private function readAttempts(string $key): array
    {
        $path = $this->path($key);

        if (!is_file($path)) {
            return [];
        }

        $raw = @file_get_contents($path);

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || !isset($data['attempts']) || !is_array($data['attempts'])) {
            return [];
        }

        $threshold = $this->now() - $this->windowSeconds;
        $attempts = [];

        foreach ($data['attempts'] as $attempt) {
            if (is_int($attempt) && $attempt > $threshold) {
                $attempts[] = $attempt;
            }
        }

        return $attempts;
    }

    /**
     * @param callable(list<int>): list<int> $callback
     */
    private function mutate(string $key, callable $callback): void
    {
        $this->ensureDirectory();

        $path = $this->path($key);
        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            return;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }

            $raw = stream_get_contents($handle);
            $attempts = [];

            if (is_string($raw) && $raw !== '') {
                $data = json_decode($raw, true);

                if (is_array($data) && isset($data['attempts']) && is_array($data['attempts'])) {
                    $threshold = $this->now() - $this->windowSeconds;

                    foreach ($data['attempts'] as $attempt) {
                        if (is_int($attempt) && $attempt > $threshold) {
                            $attempts[] = $attempt;
                        }
                    }
                }
            }

            $attempts = $callback($attempts);

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode(['attempts' => $attempts], JSON_THROW_ON_ERROR));
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0o775, true);
        }
    }

    private function path(string $key): string
    {
        return rtrim($this->directory, '/\\') . '/' . hash('sha256', $key) . '.json';
    }

    private function emailIpKey(string $email, string $ip): string
    {
        return 'email|' . strtolower(trim($email)) . '|' . $ip;
    }

    private function ipKey(string $ip): string
    {
        return 'ip|' . $ip;
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }
}
