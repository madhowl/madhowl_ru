<?php

declare(strict_types=1);

namespace Tests;

use App\Core\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase
{
    public function testCspContainsNonceAndDirectives(): void
    {
        $headers = (new SecurityHeaders('test-nonce'))->headers(false);
        $csp = $headers['Content-Security-Policy'];

        self::assertStringContainsString("script-src 'self' 'nonce-test-nonce'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("frame-ancestors 'self'", $csp);
        self::assertStringContainsString("default-src 'self'", $csp);
    }

    public function testCommonHeadersArePresent(): void
    {
        $headers = (new SecurityHeaders())->headers(false);

        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        self::assertArrayHasKey('Permissions-Policy', $headers);
        self::assertArrayNotHasKey('Strict-Transport-Security', $headers);
    }

    public function testHstsOnlyForHttpsWithPositiveAge(): void
    {
        $headers = (new SecurityHeaders())->headers(true, 31536000);

        self::assertSame('max-age=31536000', $headers['Strict-Transport-Security']);
        self::assertArrayNotHasKey('Strict-Transport-Security', (new SecurityHeaders())->headers(true, 0));
        self::assertArrayNotHasKey('Strict-Transport-Security', (new SecurityHeaders())->headers(false, 31536000));
    }

    public function testNonceIsRandomByDefault(): void
    {
        $first = (new SecurityHeaders())->nonce();
        $second = (new SecurityHeaders())->nonce();

        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{20,}$/', $first);
    }
}
