<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\PageRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SitemapController extends AbstractController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        private readonly PageRepository $pageRepository,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
        private readonly FrontView $frontView,
        private readonly SeoService $seoService,
    ) {}

    public function sitemap(ServerRequestInterface $request): ResponseInterface
    {
        $entries = [
            $this->entry($request, '/'),
            $this->entry($request, '/blog'),
            $this->entry($request, '/books'),
            $this->entry($request, '/rss'),
        ];

        foreach ($this->articleRepository->findPublishedForSitemap() as $article) {
            $entries[] = $this->entry(
                $request,
                '/post/' . $article->slug,
                ($article->updated_at ?? $article->published_at)?->toIso8601String(),
            );
        }

        foreach ($this->bookRepository->findPublishedForSitemap() as $book) {
            $entries[] = $this->entry(
                $request,
                '/books/' . $book->slug,
                ($book->updated_at ?? $book->published_at)?->toIso8601String(),
            );

            foreach ($book->chapters as $chapter) {
                $entries[] = $this->entry(
                    $request,
                    '/books/' . $book->slug . '/chapters/' . $chapter->slug,
                    $chapter->updated_at?->toIso8601String(),
                );
            }
        }

        foreach ($this->categoryService->getFlatTreeWithUrls() as $category) {
            $entries[] = $this->entry(
                $request,
                (string) $category->getAttribute('url'),
                $category->updated_at?->toIso8601String(),
            );
        }

        foreach ($this->tagRepository->findAll() as $tag) {
            $entries[] = $this->entry(
                $request,
                '/tags/' . $tag->slug,
                $tag->updated_at?->toIso8601String(),
            );
        }

        foreach ($this->pageRepository->findAll() as $page) {
            $entries[] = $this->entry(
                $request,
                '/pages/' . $page->slug,
                $page->updated_at?->toIso8601String(),
            );
        }

        $xml = $this->frontView->sitemap(['entries' => $entries]);

        $response = new Response();
        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function robots(ServerRequestInterface $request): ResponseInterface
    {
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /login',
            'Disallow: /coming-soon',
            'Disallow: /install',
            '',
            'Sitemap: ' . $this->seoService->absoluteUrl($request, '/sitemap.xml'),
        ];

        $response = new Response();
        $response->getBody()->write(implode("\n", $lines) . "\n");

        return $response
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /**
     * @return array{loc: string, lastmod: string|null}
     */
    private function entry(ServerRequestInterface $request, string $path, ?string $lastmod = null): array
    {
        return [
            'loc' => $this->seoService->absoluteUrl($request, $path),
            'lastmod' => $lastmod,
        ];
    }
}
