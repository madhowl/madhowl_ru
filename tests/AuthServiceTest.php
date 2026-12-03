<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Core\Session;
use App\Models\User;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class AuthServiceTest extends TestCase
{
    private AuthService $auth;
    private UserRepository $users;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);

        $_SESSION = [];

        $this->users = new UserRepository();
        $this->auth = new AuthService(new Session(), $this->users);

        $user = new User([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->users->save($user);
    }

    public function testSuccessfulLoginAndLogout(): void
    {
        self::assertTrue($this->auth->attempt('ADMIN@example.com', 'secret123'));
        self::assertTrue($this->auth->check());
        self::assertSame('admin@example.com', $this->auth->user()?->email);

        $this->auth->logout();

        self::assertFalse($this->auth->check());
    }

    public function testInvalidPasswordIsRejected(): void
    {
        self::assertFalse($this->auth->attempt('admin@example.com', 'wrong'));
        self::assertFalse($this->auth->check());
    }

    public function testLoginIsLockedAfterFiveFailures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertFalse($this->auth->attempt('admin@example.com', 'wrong'));
        }

        self::assertTrue($this->auth->isLocked());
        self::assertFalse($this->auth->attempt('admin@example.com', 'secret123'));
    }
}
