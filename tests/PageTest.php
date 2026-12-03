<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Pagination\Page;
use App\Core\Pagination\PaginationPresenter;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

final class PageTest extends TestCase
{
    public function testEmptyPageIsClampedToFirstPage(): void
    {
        $page = new Page(new Collection(), 0, 10, 0);

        self::assertSame(1, $page->currentPage);
        self::assertSame(1, $page->lastPage());
        self::assertSame(0, $page->from());
        self::assertSame(0, $page->to());
        self::assertTrue($page->isEmpty());
        self::assertFalse($page->hasPrevious());
        self::assertFalse($page->hasNext());
    }

    public function testPageRangeAndClamping(): void
    {
        $page = new Page(new Collection(range(1, 10)), 35, 10, 3);

        self::assertSame(3, $page->currentPage);
        self::assertSame(4, $page->lastPage());
        self::assertSame(20, $page->offset());
        self::assertSame(21, $page->from());
        self::assertSame(30, $page->to());
        self::assertTrue($page->hasPrevious());
        self::assertTrue($page->hasNext());

        $clamped = new Page(new Collection(range(1, 10)), 35, 10, 999);

        self::assertSame(4, $clamped->currentPage);
        self::assertFalse($clamped->hasNext());
    }

    public function testPresenterBuildsPageNumbersAndUrls(): void
    {
        $presenter = new PaginationPresenter();
        $page = new Page(new Collection(array_fill(0, 10, 1)), 100, 10, 5);

        $result = $presenter->present($page, '/blog', ['q' => 'php']);

        self::assertSame(5, $result['current_page']);
        self::assertSame(10, $result['last_page']);
        self::assertSame(100, $result['total']);
        self::assertSame(41, $result['from']);
        self::assertSame(50, $result['to']);
        self::assertContains('/blog?q=php&page=1', array_column($result['pages'], 'url'));
    }
}
