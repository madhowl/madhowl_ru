<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Формирует nonce и набор security-заголовков для ответа.
 */
final class SecurityHeaders
{
    private readonly string $nonce;

    public function __construct(?string $nonce = null)
    {
        $this->nonce = $nonce ?? rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    /**
     * @return array<string, string>
     */
    public function headers(bool $https, int $hstsMaxAge = 0): array
    {
        $headers = [
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$this->nonce}'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: blob:",
                "font-src 'self' data:",
                "connect-src 'self' blob:",
                "media-src 'self'",
                "object-src 'none'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
            ]),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];

        if ($https && $hstsMaxAge > 0) {
            $headers['Strict-Transport-Security'] = 'max-age=' . $hstsMaxAge;
        }

        return $headers;
    }
}
