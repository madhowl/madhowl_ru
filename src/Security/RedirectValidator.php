<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Проверяет адрес возврата после входа, чтобы исключить open redirect.
 */
final class RedirectValidator
{
    private const int MAX_LENGTH = 2048;

    public function validate(mixed $redirect, string $fallback = '/admin'): string
    {
        if (!is_string($redirect) || $redirect === '' || strlen($redirect) > self::MAX_LENGTH) {
            return $fallback;
        }

        if (
            $redirect[0] !== '/'
            || str_starts_with($redirect, '//')
            || str_contains($redirect, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $redirect) === 1
            || preg_match('/%2f|%5c/i', $redirect) === 1
        ) {
            return $fallback;
        }

        $parts = parse_url($redirect);

        if (
            $parts === false
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return $fallback;
        }

        $path = $parts['path'] ?? '';

        if (!is_string($path) || !str_starts_with($path, '/')) {
            return $fallback;
        }

        $query = isset($parts['query']) && is_string($parts['query']) ? '?' . $parts['query'] : '';

        return $path . $query;
    }
}
