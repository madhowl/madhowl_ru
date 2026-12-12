<?php

declare(strict_types=1);

namespace Tests;

use App\Security\RedirectValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedirectValidatorTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function allowedRedirects(): array
    {
        return [
            'admin' => ['/admin', '/admin'],
            'admin page' => ['/admin/articles?page=2', '/admin/articles?page=2'],
            'post' => ['/post/php-8-3', '/post/php-8-3'],
            'query only' => ['/?q=test', '/?q=test'],
        ];
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function rejectedRedirects(): array
    {
        return [
            'backslash host' => ['/\\evil.com'],
            'double slash' => ['//evil.com'],
            'absolute url' => ['https://evil.com'],
            'scheme relative' => ['evil.com'],
            'javascript' => ['javascript:alert(1)'],
            'encoded backslash' => ['/%5Cevil.com'],
            'encoded slash' => ['/%2F%2Fevil.com'],
            'control chars' => ["/admin\nLocation: https://evil.com"],
            'empty' => [''],
            'null' => [null],
            'array' => [['/admin']],
        ];
    }

    #[DataProvider('allowedRedirects')]
    public function testAllowsLocalRedirects(mixed $redirect, string $expected): void
    {
        self::assertSame($expected, (new RedirectValidator())->validate($redirect));
    }

    #[DataProvider('rejectedRedirects')]
    public function testRejectsDangerousRedirects(mixed $redirect): void
    {
        self::assertSame('/admin', (new RedirectValidator())->validate($redirect));
    }

    public function testUsesCustomFallback(): void
    {
        self::assertSame('/login', (new RedirectValidator())->validate('//evil.com', '/login'));
    }
}
