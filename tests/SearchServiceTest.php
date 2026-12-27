<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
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
        self::assertSame('Первая строка ', $snippet['before']);
        self::assertSame(' и хвост', $snippet['after']);
        self::assertStringNotContainsString('<', $snippet['before'] . $snippet['after']);
        self::assertStringNotContainsString('  ', $snippet['before']);
        self::assertStringNotContainsString('  ', $snippet['after']);
        self::assertStringContainsString('Первая строка', $snippet['before']);
        self::assertStringContainsString('и хвост', $snippet['after']);
    }

    public function testSnippetSupportsBooksChaptersAndPlainStrings(): void
    {
        $book = new Book([
            'title' => 'Книга о PHP',
            'annotation' => '<p>Подробная аннотация про Eloquent.</p>',
        ]);
        $bookSnippet = (new SearchService())->snippet($book, 'Eloquent');

        self::assertSame('Eloquent', $bookSnippet['match']);
        self::assertStringContainsString('Подробная аннотация про', $bookSnippet['before']);
        self::assertStringNotContainsString('<', $bookSnippet['before']);

        $fallbackBook = new Book(['title' => 'Книга', 'subtitle' => 'Подзаголовок про поиск']);
        $fallbackSnippet = (new SearchService())->snippet($fallbackBook, 'поиск');
        self::assertSame('поиск', $fallbackSnippet['match']);
        self::assertStringContainsString('Подзаголовок про', $fallbackSnippet['before']);

        $chapter = new BookChapter(['content' => '<p>Текст главы про Eloquent.</p>']);
        $chapterSnippet = (new SearchService())->snippet($chapter, 'Eloquent');
        self::assertSame('Eloquent', $chapterSnippet['match']);
        self::assertStringContainsString('Текст главы про', $chapterSnippet['before']);

        $stringSnippet = (new SearchService())->snippet('<p>Строка про Eloquent.</p>', 'Eloquent');
        self::assertSame('Eloquent', $stringSnippet['match']);
        self::assertStringContainsString('Строка про', $stringSnippet['before']);
    }

    public function testSnippetAddsSpaceBetweenBlocksAndPreservesSpaceBeforeMatch(): void
    {
        $chapter = new BookChapter([
            'content' => '<h2>Введение</h2><p>Текст главы про Eloquent и ORM.</p>',
        ]);
        $snippet = (new SearchService())->snippet($chapter, 'Eloquent');

        self::assertSame('Eloquent', $snippet['match']);
        self::assertSame('Введение Текст главы про ', $snippet['before']);
        self::assertSame(' и ORM.', $snippet['after']);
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
