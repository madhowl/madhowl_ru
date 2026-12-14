<?php

declare(strict_types=1);

namespace Tests;

use App\Install\InstallSession;
use PHPUnit\Framework\TestCase;

final class InstallSessionTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testCsrfTokenIsStableAndValidated(): void
    {
        $session = new InstallSession();
        $token = $session->csrfToken();

        self::assertSame($token, $session->csrfToken());
        self::assertSame(64, strlen($token));
        self::assertTrue($session->validateCsrf($token));
        self::assertFalse($session->validateCsrf('wrong'));
        self::assertFalse($session->validateCsrf(''));
        self::assertFalse($session->validateCsrf(null));
    }

    public function testAuthorizeMarksSessionAndRotatesToken(): void
    {
        $session = new InstallSession();
        $token = $session->csrfToken();

        $session->authorize();

        self::assertTrue($session->isAuthorized());
        self::assertNotSame($token, $session->csrfToken());
        self::assertTrue($session->validateCsrf($session->csrfToken()));
        self::assertFalse($session->validateCsrf($token));
    }

    public function testStateCanBeStoredReadAndForgotten(): void
    {
        $session = new InstallSession();

        self::assertSame([], $session->state());

        $state = ['db' => ['driver' => 'sqlite', 'database' => '/storage/test.sqlite']];
        $session->putState($state);

        self::assertSame($state, $session->state());

        $session->forgetState();

        self::assertSame([], $session->state());
    }

    public function testClearResetsAuthorizationAndState(): void
    {
        $session = new InstallSession();
        $session->authorize();
        $session->putState(['site' => ['site_name' => 'Блог']]);

        $session->clear();

        self::assertFalse($session->isAuthorized());
        self::assertSame([], $session->state());
        self::assertSame([], $_SESSION);
    }
}
