<?php

declare(strict_types=1);

namespace Tests;

use App\Security\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    private PasswordPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new PasswordPolicy();
    }

    public function testStrongPasswordPasses(): void
    {
        self::assertSame([], $this->policy->validate('Vj7#mQ2pLx9a', 'admin@example.com', 'Администратор'));
    }

    public function testShortPasswordIsRejected(): void
    {
        $errors = $this->policy->validate('Short1', '', '');

        self::assertNotEmpty($errors);
        self::assertStringContainsString('12', $errors[0]);
    }

    public function testPasswordWithoutDigitIsRejected(): void
    {
        self::assertNotEmpty($this->policy->validate('OnlyLettersHere', '', ''));
    }

    public function testPasswordWithoutLetterIsRejected(): void
    {
        self::assertNotEmpty($this->policy->validate('123456789012', '', ''));
    }

    public function testPasswordContainingEmailLocalPartIsRejected(): void
    {
        self::assertNotEmpty($this->policy->validate('admin-Str0ng-Pass', 'admin@example.com', ''));
    }

    public function testCommonPasswordIsRejected(): void
    {
        self::assertNotEmpty($this->policy->validate('password1234', '', ''));
    }

    public function testTooLongPasswordIsRejected(): void
    {
        self::assertNotEmpty($this->policy->validate(str_repeat('a1', 40), '', ''));
    }
}
