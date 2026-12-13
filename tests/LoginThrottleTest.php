<?php

declare(strict_types=1);

namespace Tests;

use App\Core\LoginThrottle;
use PHPUnit\Framework\TestCase;

final class LoginThrottleTest extends TestCase
{
    private string $directory;
    private int $now = 1_000_000;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mvc-throttle-' . bin2hex(random_bytes(6));
        $this->now = 1_000_000;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    private function throttle(int $emailIpLimit = 5, int $ipLimit = 25, int $window = 900): LoginThrottle
    {
        return new LoginThrottle(
            $this->directory,
            $emailIpLimit,
            $ipLimit,
            $window,
            fn(): int => $this->now,
        );
    }

    public function testBlocksAfterEmailIpLimit(): void
    {
        $throttle = $this->throttle();

        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($throttle->isBlocked('admin@example.com', '10.0.0.1'));
            $throttle->recordFailure('admin@example.com', '10.0.0.1');
        }

        self::assertTrue($throttle->isBlocked('admin@example.com', '10.0.0.1'));
        self::assertFalse($throttle->isBlocked('other@example.com', '10.0.0.1'));
        self::assertFalse($throttle->isBlocked('admin@example.com', '10.0.0.2'));
    }

    public function testBlocksByIpAcrossEmails(): void
    {
        $throttle = $this->throttle(5, 3);

        for ($i = 0; $i < 3; $i++) {
            $throttle->recordFailure('user' . $i . '@example.com', '10.0.0.1');
        }

        self::assertTrue($throttle->isBlocked('new@example.com', '10.0.0.1'));
        self::assertFalse($throttle->isBlocked('new@example.com', '10.0.0.2'));
    }

    public function testWindowExpires(): void
    {
        $throttle = $this->throttle(2, 25, 900);

        $throttle->recordFailure('admin@example.com', '10.0.0.1');
        $throttle->recordFailure('admin@example.com', '10.0.0.1');

        self::assertTrue($throttle->isBlocked('admin@example.com', '10.0.0.1'));
        self::assertSame(900, $throttle->retryAfter('admin@example.com', '10.0.0.1'));

        $this->now += 901;

        self::assertFalse($throttle->isBlocked('admin@example.com', '10.0.0.1'));
        self::assertSame(0, $throttle->retryAfter('admin@example.com', '10.0.0.1'));
    }

    public function testClearRemovesEmailIpCounter(): void
    {
        $throttle = $this->throttle();

        for ($i = 0; $i < 5; $i++) {
            $throttle->recordFailure('admin@example.com', '10.0.0.1');
        }

        $throttle->clear('admin@example.com', '10.0.0.1');

        self::assertFalse($throttle->isBlocked('admin@example.com', '10.0.0.1'));
    }

    public function testRetryAfterUsesOldestAttempt(): void
    {
        $throttle = $this->throttle(2, 25, 900);

        $throttle->recordFailure('admin@example.com', '10.0.0.1');
        $this->now += 100;
        $throttle->recordFailure('admin@example.com', '10.0.0.1');

        self::assertSame(800, $throttle->retryAfter('admin@example.com', '10.0.0.1'));
    }
}
