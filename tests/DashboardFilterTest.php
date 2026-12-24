<?php

declare(strict_types=1);

namespace Tests;

use App\Filters\DashboardFilter;
use App\Models\ViewTarget;
use PHPUnit\Framework\TestCase;

final class DashboardFilterTest extends TestCase
{
    public function testDefaultsForAdminAndEditor(): void
    {
        $admin = DashboardFilter::fromQuery([], true);

        self::assertSame(30, $admin->range);
        self::assertSame('all', $admin->scope);
        self::assertSame('all', $admin->type);
        self::assertNull($admin->authorId(5));
        self::assertNull($admin->viewTarget());

        $editor = DashboardFilter::fromQuery(['scope' => 'all'], false);

        self::assertSame(30, $editor->range);
        self::assertSame('mine', $editor->scope);
        self::assertSame(5, $editor->authorId(5));
        self::assertSame(0, $editor->authorId(0));
    }

    public function testParsesValidRangeAndType(): void
    {
        foreach ([7, 14, 30, 90] as $range) {
            $filter = DashboardFilter::fromQuery(['range' => (string) $range], true);
            self::assertSame($range, $filter->range);
        }

        self::assertSame(ViewTarget::Article, DashboardFilter::fromQuery(['type' => 'article'], true)->viewTarget());
        self::assertSame(ViewTarget::Book, DashboardFilter::fromQuery(['type' => 'book'], true)->viewTarget());
        self::assertSame(ViewTarget::Chapter, DashboardFilter::fromQuery(['type' => 'chapter'], true)->viewTarget());
        self::assertSame('mine', DashboardFilter::fromQuery(['scope' => 'mine'], true)->scope);
    }

    public function testNormalizesInvalidValues(): void
    {
        $filter = DashboardFilter::fromQuery([
            'range' => '365',
            'scope' => 'unknown',
            'type' => 'video',
        ], true);

        self::assertSame(30, $filter->range);
        self::assertSame('all', $filter->scope);
        self::assertSame('all', $filter->type);
        self::assertNull($filter->viewTarget());

        $filter = DashboardFilter::fromQuery([
            'range' => 'abc',
            'scope' => 'mine',
            'type' => 'BOOK',
        ], true);

        self::assertSame(30, $filter->range);
        self::assertSame('mine', $filter->scope);
        self::assertSame('all', $filter->type);
    }

    public function testToQueryOmitsDefaultsAndKeepsNonDefaultParameters(): void
    {
        $admin = DashboardFilter::fromQuery([], true);
        self::assertSame([], $admin->toQuery());
        self::assertSame(['range' => 7], $admin->toQuery(['range' => 7]));
        self::assertSame(['scope' => 'mine'], $admin->toQuery(['scope' => 'mine']));
        self::assertSame(['type' => 'book'], $admin->toQuery(['type' => 'book']));

        $editor = DashboardFilter::fromQuery(['range' => '14', 'scope' => 'all', 'type' => 'chapter'], false);
        self::assertSame(['range' => 14, 'type' => 'chapter'], $editor->toQuery());
        self::assertSame(['range' => 90, 'type' => 'article'], $editor->toQuery(['range' => 90, 'type' => 'article']));
        self::assertSame(['range' => 14, 'type' => 'chapter'], $editor->toQuery(['range' => 999, 'type' => 'bad']));
    }
}
