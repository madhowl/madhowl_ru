<?php

declare(strict_types=1);

namespace Tests;

use App\Core\RequestContext;
use PHPUnit\Framework\TestCase;

final class RequestContextTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server = [];
    /** @var array<string, mixed> */
    private array $env = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->env = $_ENV;
        unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_FOR']);
        unset($_ENV['TRUST_PROXY']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV = $this->env;
    }

    public function testDetectsHttpsFromServer(): void
    {
        $_SERVER['HTTPS'] = 'on';
        self::assertTrue(RequestContext::isHttps());

        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = 80;
        self::assertFalse(RequestContext::isHttps());

        $_SERVER['SERVER_PORT'] = 443;
        self::assertTrue(RequestContext::isHttps());
    }

    public function testForwardedProtoIsIgnoredWithoutTrustProxy(): void
    {
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['SERVER_PORT'] = 80;

        self::assertFalse(RequestContext::isHttps());
    }

    public function testForwardedProtoIsUsedWithTrustProxy(): void
    {
        $_ENV['TRUST_PROXY'] = '1';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['SERVER_PORT'] = 80;

        self::assertTrue(RequestContext::isHttps());
    }

    public function testClientIpFallsBackToRemoteAddr(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

        self::assertSame('203.0.113.10', RequestContext::clientIp());
    }

    public function testClientIpUsesForwardedHeaderOnlyWhenTrusted(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.10, 10.0.0.1';

        self::assertSame('10.0.0.1', RequestContext::clientIp());

        $_ENV['TRUST_PROXY'] = '1';

        self::assertSame('203.0.113.10', RequestContext::clientIp());
    }
}
