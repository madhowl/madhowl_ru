<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Article;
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

    private function article(): Article
    {
        $author = new User();
        $author->name = 'Михаил';

        $article = new Article();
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
}
