<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Единая точка определения схемы запроса и IP клиента.
 *
 * X-Forwarded-* учитываются только при TRUST_PROXY=1.
 */
final class RequestContext
{
    public static function isHttps(): bool
    {
        if (self::trustProxy()) {
            $proto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));

            if ($proto !== '') {
                return $proto === 'https';
            }
        }

        $https = $_SERVER['HTTPS'] ?? '';

        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        return (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function clientIp(): string
    {
        if (self::trustProxy()) {
            $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');

            foreach (explode(',', $forwarded) as $candidate) {
                $candidate = trim($candidate);

                if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return $candidate;
                }
            }
        }

        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    private static function trustProxy(): bool
    {
        $value = $_ENV['TRUST_PROXY'] ?? $_SERVER['TRUST_PROXY'] ?? '0';
        $value = is_string($value) ? strtolower(trim($value)) : '0';

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
