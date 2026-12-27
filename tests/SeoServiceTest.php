<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\User;
use App\Services\SeoService;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class SeoServiceTest extends TestCase
{
    private SeoService $service;

    protected function setUp(): void
    {
        $this->service = new SeoService([
            'name' => 'MADHOWL',
            'author' => 'madhowl.ru',
            'description' => 'Блог о веб-разработке.',
            'url' => 'https://example.com',
            'assets_base' => '',
        ]);
    }

    public function testPageMetadataContainsCanonicalOpenGraphAndBreadcrumbs(): void
    {
        $request = $this->request('https://example.com/blog?page=2', ['page' => '2']);

        $meta = $this->service->forPage(
            $request,
            'MADHOWL — Блог',
            'Описание <b>страницы</b>',
            null,
            'website',
            [
                ['label' => 'Главная', 'url' => '/'],
                ['label' => 'Блог'],
            ],
        );

        self::assertSame('MADHOWL — Блог', $meta['title']);
        self::assertSame('Описание страницы', $meta['description']);
        self::assertSame('https://example.com/blog?page=2', $meta['canonical']);
        self::assertSame('https://example.com/images/default-cover.jpg', $meta['image']);
        self::assertSame('website', $meta['type']);

        self::assertSame('WebSite', $meta['schemas'][0]['@type']);
        self::assertSame('BreadcrumbList', $meta['schemas'][1]['@type']);

        $items = $meta['schemas'][1]['itemListElement'];
        self::assertSame('https://example.com/', $items[0]['item']);
        self::assertSame('https://example.com/blog?page=2', $items[1]['item']);
    }

    public function testArticleMetadataIncludesArticleSchema(): void
    {
        $article = $this->article();
        $request = $this->request('https://example.com/post/test-article');

        $meta = $this->service->forArticle($request, $article);

        self::assertSame('article', $meta['type']);
        self::assertSame('https://example.com/images/posts/test.jpg', $meta['image']);
        self::assertSame('MADHOWL — Тестовая статья', $meta['title']);

        $schema = $meta['schemas'][count($meta['schemas']) - 1];

        self::assertSame('Article', $schema['@type']);
        self::assertSame('Тестовая статья', $schema['headline']);
        self::assertSame('Краткое описание', $schema['description']);
        self::assertSame('2026-01-02T03:04:05+00:00', $schema['datePublished']);
        self::assertSame('2026-02-03T04:05:06+00:00', $schema['dateModified']);
        self::assertSame('Михаил', $schema['author']['name']);
    }

    public function testImageUsesConfiguredAssetsBase(): void
    {
        $service = new SeoService([
            'name' => 'MADHOWL',
            'author' => 'madhowl.ru',
            'description' => 'Блог.',
            'url' => 'https://example.com',
            'assets_base' => 'https://cdn.example.com/blog',
        ]);

        self::assertSame(
            'https://cdn.example.com/blog/images/posts/test.jpg',
            $service->image($this->request('https://example.com/'), 'images/posts/test.jpg'),
        );
    }

    public function testBaseUrlFallsBackToRequestWhenSiteUrlIsEmpty(): void
    {
        $service = new SeoService([
            'name' => 'MADHOWL',
            'author' => 'madhowl.ru',
            'description' => 'Блог.',
            'url' => '',
            'assets_base' => '',
        ]);

        self::assertSame(
            'https://example.com',
            $service->baseUrl($this->request('https://example.com/blog')),
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function request(string $uri, array $query = []): ServerRequestInterface
    {
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('GET', $uri);

        return $query === [] ? $request : $request->withQueryParams($query);
    }

    public function testBookMetadataIncludesBookSchemaAndBreadcrumbs(): void
    {
        $book = $this->book();
        $request = $this->request('https://example.com/books/test-book');

        $meta = $this->service->forBook($request, $book, [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги', 'url' => '/books'],
            ['label' => 'Тестовая книга'],
        ]);

        self::assertSame('MADHOWL — Тестовая книга', $meta['title']);
        self::assertSame('Аннотация книги', $meta['description']);
        self::assertSame('https://example.com/books/test-book', $meta['canonical']);
        self::assertSame('https://example.com/images/posts/books/cover.jpg', $meta['image']);
        self::assertSame('book', $meta['type']);

        $crumbs = $meta['schemas'][1];
        self::assertSame('BreadcrumbList', $crumbs['@type']);
        self::assertCount(3, $crumbs['itemListElement']);
        self::assertSame('https://example.com/books/test-book', $crumbs['itemListElement'][2]['item']);

        $schema = $meta['schemas'][count($meta['schemas']) - 1];
        self::assertSame('Book', $schema['@type']);
        self::assertSame('Тестовая книга', $schema['name']);
        self::assertSame('https://example.com/books/test-book', $schema['url']);
        self::assertSame('Аннотация книги', $schema['description']);
        self::assertSame('Подзаголовок книги', $schema['alternativeHeadline']);
        self::assertSame('Михаил', $schema['author']['name']);
        self::assertSame('https://schema.org/EBook', $schema['bookFormat']);
        self::assertSame('2026-01-02T03:04:05+00:00', $schema['datePublished']);
        self::assertSame('2026-02-03T04:05:06+00:00', $schema['dateModified']);
        self::assertSame('https://example.com/books/test-book#book', $schema['@id']);
    }

    public function testBookDescriptionFallsBackToSubtitleThenMetaDescription(): void
    {
        $request = $this->request('https://example.com/books/test-book');

        $subtitleBook = $this->book();
        $subtitleBook->annotation = null;
        $subtitleMeta = $this->service->forBook($request, $subtitleBook);
        self::assertSame('Подзаголовок книги', $subtitleMeta['description']);

        $metaBook = $this->book();
        $metaBook->annotation = null;
        $metaBook->subtitle = null;
        $metaBook->meta_description = 'Meta описание книги';
        $metaMeta = $this->service->forBook($request, $metaBook);
        self::assertSame('Meta описание книги', $metaMeta['description']);
    }

    public function testBookChapterMetadataIncludesChapterSchema(): void
    {
        $book = $this->book();
        $chapter = $this->chapter($book);
        $request = $this->request('https://example.com/books/test-book/chapters/intro');

        $meta = $this->service->forBookChapter($request, $book, $chapter, [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Книги', 'url' => '/books'],
            ['label' => 'Тестовая книга', 'url' => '/books/test-book'],
            ['label' => 'Введение'],
        ]);

        self::assertSame('MADHOWL — Введение', $meta['title']);
        self::assertStringContainsString('Текст первой главы', $meta['description']);
        self::assertStringNotContainsString('<p>', $meta['description']);
        self::assertSame('https://example.com/books/test-book/chapters/intro', $meta['canonical']);
        self::assertSame('https://example.com/images/posts/books/cover.jpg', $meta['image']);
        self::assertSame('article', $meta['type']);

        $schema = $meta['schemas'][count($meta['schemas']) - 1];
        self::assertSame('Chapter', $schema['@type']);
        self::assertSame('Введение', $schema['name']);
        self::assertSame('https://example.com/books/test-book/chapters/intro', $schema['url']);
        self::assertSame('https://example.com/books/test-book/chapters/intro', $schema['mainEntityOfPage']['@id']);
        self::assertStringContainsString('Текст первой главы', $schema['description']);
        self::assertSame('Михаил', $schema['author']['name']);
        self::assertSame('Тестовая книга', $schema['isPartOf']['name']);
        self::assertSame('https://example.com/books/test-book', $schema['isPartOf']['url']);
        self::assertSame('2026-01-02T03:04:05+00:00', $schema['datePublished']);
        self::assertSame('2026-02-03T04:05:06+00:00', $schema['dateModified']);
    }

    private function article(): Article
    {
        $author = new User();
        $author->name = 'Михаил';

        $article = new Article();
        $article->setDateFormat('Y-m-d H:i:s');
        $article->title = 'Тестовая статья';
        $article->slug = 'test-article';
        $article->excerpt = 'Краткое описание';
        $article->content = '<p>Текст статьи</p>';
        $article->cover_path = 'images/posts/test.jpg';
        $article->published_at = Carbon::parse('2026-01-02 03:04:05');
        $article->updated_at = Carbon::parse('2026-02-03 04:05:06');
        $article->setRelation('author', $author);

        return $article;
    }

    private function book(): Book
    {
        $author = new User();
        $author->name = 'Михаил';

        $book = new Book();
        $book->setDateFormat('Y-m-d H:i:s');
        $book->type = BookType::Textbook;
        $book->status = BookStatus::Published;
        $book->title = 'Тестовая книга';
        $book->slug = 'test-book';
        $book->subtitle = 'Подзаголовок книги';
        $book->annotation = 'Аннотация книги';
        $book->meta_description = 'Meta описание';
        $book->cover_path = 'images/posts/books/cover.jpg';
        $book->published_at = Carbon::parse('2026-01-02 03:04:05');
        $book->created_at = Carbon::parse('2026-01-01 00:00:00');
        $book->updated_at = Carbon::parse('2026-02-03 04:05:06');
        $book->setRelation('author', $author);

        return $book;
    }

    private function chapter(Book $book): BookChapter
    {
        $chapter = new BookChapter();
        $chapter->setDateFormat('Y-m-d H:i:s');
        $chapter->book_id = 1;
        $chapter->title = 'Введение';
        $chapter->slug = 'intro';
        $chapter->content = '<p>Текст первой главы про книги.</p>';
        $chapter->sort_order = 1;
        $chapter->created_at = Carbon::parse('2026-01-03 00:00:00');
        $chapter->updated_at = Carbon::parse('2026-02-03 04:05:06');
        $chapter->setRelation('book', $book);

        return $chapter;
    }
}
