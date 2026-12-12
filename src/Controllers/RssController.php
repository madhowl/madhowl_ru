<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Article;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RssController extends AbstractFrontController
{
    /**
     * @param array<string, mixed> $siteConfig
     */
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
        private readonly array $siteConfig,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $siteUrl = rtrim($this->seoService->baseUrl($request), '/');
        $items = $this->feedItems($siteUrl, true);

        $xml = $this->frontView->render('rss/feed.xml.twig', [
            'site_url' => $siteUrl,
            'site_name' => (string) $this->siteConfig['name'],
            'site_description' => (string) $this->siteConfig['description'],
            'items' => $items,
            'last_build_date' => date(DATE_RSS),
        ]);

        $response = new Response();
        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/rss+xml; charset=UTF-8')
            ->withHeader('Cache-Control', 'public, max-age=300');
    }

    public function page(ServerRequestInterface $request): ResponseInterface
    {
        $siteUrl = rtrim($this->seoService->baseUrl($request), '/');
        $items = $this->feedItems($siteUrl, false);

        return $this->responseWrapper($this->frontView->render(
            'pages/rss.html.twig',
            $this->frontContext([
                'page_meta' => $this->seoService->forPage(
                    $request,
                    $this->seoService->title('RSS'),
                    'Последние материалы блога MADHOWL в RSS-ленте.',
                ),
                'active_nav' => 'rss',
                'feed' => $items,
                'feed_url' => '/rss.xml',
            ])
        ));
    }

    /**
     * @return array<int, array{title: string, url: string, guid: string, description: string, excerpt: string, author: string, date: string, date_display: string}>
     */
    private function feedItems(string $siteUrl, bool $forXml): array
    {
        $fallbackAuthor = (string) $this->siteConfig['author'];
        $articles = $this->articleRepository->findLatestPublished(20);

        return $articles->map(static function (Article $article) use ($siteUrl, $fallbackAuthor, $forXml): array {
            $url = $siteUrl . '/post/' . $article->slug;
            $excerpt = trim(strip_tags((string) ($article->excerpt ?? '')));
            $content = trim(strip_tags((string) ($article->content ?? '')));
            $description = $excerpt !== '' ? $excerpt : mb_substr($content, 0, 300);
            $date = ($article->published_at ?? $article->created_at)?->toRssString() ?? date(DATE_RSS);

            return [
                'title' => (string) $article->title,
                'url' => $forXml ? $url : '/post/' . $article->slug,
                'guid' => $url,
                'description' => $description,
                'excerpt' => $description,
                'author' => (string) ($article->author->name ?? $fallbackAuthor),
                'date' => $date,
                'date_display' => ($article->published_at ?? $article->created_at)?->format('d.m.Y') ?? '',
            ];
        })->all();
    }
}
