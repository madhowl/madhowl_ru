<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Article;
use App\Services\SearchService;
use PHPUnit\Framework\TestCase;

final class SearchServiceTest extends TestCase
{
    public function testSnippetHighlightsTermInContent(): void
    {
        $article = new Article([
            'content' => '<p>Мы пишем про Eloquent и базы данных.</p>',
        ]);
        $snippet = (new SearchService())->snippet($article, 'Eloquent');

        self::assertSame('Eloquent', $snippet['match']);
        self::assertStringContainsString('пишем про', $snippet['before']);
        self::assertStringContainsString('и базы данных', $snippet['after']);
        self::assertStringNotContainsString('<p>', $snippet['before']);
    }

    public function testSnippetPrefersExcerpt(): void
    {
        $article = new Article([
            'excerpt' => 'Короткое описание про поиск по статьям',
            'content' => '<p>Очень длинный текст, в котором тоже встречается поиск.</p>',
        ]);
        $snippet = (new SearchService())->snippet($article, 'поиск');

        self::assertSame('поиск', $snippet['match']);
        self::assertStringContainsString('Короткое описание про', $snippet['before']);
        self::assertStringContainsString('по статьям', $snippet['after']);
    }

    public function testSnippetFallsBackWhenTermIsMissing(): void
    {
        $article = new Article(['content' => 'Текст без совпадений.']);
        $snippet = (new SearchService())->snippet($article, 'Eloquent');

        self::assertSame('', $snippet['match']);
        self::assertSame('', $snippet['after']);
        self::assertSame('Текст без совпадений.', $snippet['before']);
    }

    public function testSnippetCollapsesWhitespaceAndStripsTags(): void
    {
        $article = new Article([
            'content' => "<div>Первая строка</div>\n\n   <strong>поиск</strong>   и   хвост",
        ]);
        $snippet = (new SearchService())->snippet($article, 'поиск');

        self::assertSame('поиск', $snippet['match']);
        self::assertStringNotContainsString('<', $snippet['before'] . $snippet['after']);
        self::assertStringNotContainsString('  ', $snippet['before'] . $snippet['after']);
        self::assertStringContainsString('Первая строка', $snippet['before']);
        self::assertStringContainsString('и хвост', $snippet['after']);
    }

    public function testLongTextIsTruncatedWithEllipsis(): void
    {
        $article = new Article(['content' => str_repeat('слово ', 100)]);
        $snippet = (new SearchService())->snippet($article, 'отсутствует');

        self::assertSame('', $snippet['match']);
        self::assertStringEndsWith('…', $snippet['before']);
    }

    public function testSnippetAddsEllipsisAroundFoundFragment(): void
    {
        $article = new Article([
            'content' => str_repeat('начало ', 40) . 'поиск' . str_repeat(' хвост', 60),
        ]);
        $snippet = (new SearchService())->snippet($article, 'поиск');

        self::assertSame('поиск', $snippet['match']);
        self::assertStringStartsWith('…', $snippet['before']);
        self::assertStringEndsWith('…', $snippet['after']);
    }
}
