<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Services\SettingsService;
use App\Views\FrontView;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class RssController extends AbstractFrontController
{
    private const int FEED_LIMIT = 20;

    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
        private readonly SettingsService $settingsService,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $siteUrl = rtrim($this->seoService->baseUrl($request), '/');
        $items = $this->feedItems($siteUrl, true);
        $site = $this->settingsService->site();

        $xml = $this->frontView->render('rss/feed.xml.twig', [
            'site_url' => $siteUrl,
            'site_name' => $site['name'],
            'site_description' => $site['description'],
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
                    'Последние материалы блога MADHOWL: статьи, книги и главы.',
                ),
                'active_nav' => 'rss',
                'feed' => $items,
                'feed_url' => '/rss.xml',
            ])
        ));
    }

    /**
     * @return array<int, array{
     *     title: string,
     *     url: string,
     *     guid: string,
     *     description: string,
     *     excerpt: string,
     *     author: string,
     *     date: string,
     *     date_display: string,
     *     kind: string,
     *     kind_label: string
     * }>
     */
    private function feedItems(string $siteUrl, bool $forXml): array
    {
        $fallbackAuthor = $this->settingsService->site()['author'];
        $items = [];

        foreach ($this->articleRepository->findLatestPublished(self::FEED_LIMIT) as $article) {
            /** @var Article $article */
            $date = $article->published_at ?? $article->created_at;
            $excerpt = trim(strip_tags((string) ($article->excerpt ?? '')));
            $content = trim(strip_tags((string) ($article->content ?? '')));
            $description = $excerpt !== '' ? $excerpt : mb_substr($content, 0, 300);
            $path = '/post/' . $article->slug;

            $items[] = $this->item(
                kind: 'article',
                kindLabel: 'Статья',
                title: (string) $article->title,
                path: $path,
                siteUrl: $siteUrl,
                forXml: $forXml,
                description: $description,
                author: (string) ($article->author->name ?? $fallbackAuthor),
                date: $date,
            );
        }

        foreach ($this->bookRepository->findPublishedForFeed(self::FEED_LIMIT) as $book) {
            /** @var Book $book */
            $date = $book->published_at ?? $book->created_at;
            $description = '';

            foreach ([$book->annotation, $book->subtitle, $book->meta_description] as $candidate) {
                $text = trim(strip_tags((string) ($candidate ?? '')));

                if ($text !== '') {
                    $description = mb_substr($text, 0, 300);
                    break;
                }
            }

            $items[] = $this->item(
                kind: 'book',
                kindLabel: 'Книга',
                title: (string) $book->title,
                path: '/books/' . $book->slug,
                siteUrl: $siteUrl,
                forXml: $forXml,
                description: $description,
                author: (string) ($book->author->name ?? $fallbackAuthor),
                date: $date,
            );
        }

        foreach ($this->bookRepository->findLatestChaptersForFeed(self::FEED_LIMIT) as $chapter) {
            /** @var BookChapter $chapter */
            $book = $chapter->book;

            if ($book === null) {
                continue;
            }

            $date = $chapter->created_at ?? $book->published_at;
            $content = trim(strip_tags((string) ($chapter->content ?? '')));
            $description = mb_substr($content, 0, 300);

            $items[] = $this->item(
                kind: 'chapter',
                kindLabel: 'Глава',
                title: (string) $chapter->title,
                path: '/books/' . $book->slug . '/chapters/' . $chapter->slug,
                siteUrl: $siteUrl,
                forXml: $forXml,
                description: $description,
                author: (string) ($book->author->name ?? $fallbackAuthor),
                date: $date,
            );
        }

        usort(
            $items,
            static fn(array $left, array $right): int => [$right['sort_ts'], $right['sort_id']] <=> [$left['sort_ts'], $left['sort_id']],
        );

        $items = array_slice($items, 0, self::FEED_LIMIT);

        return array_map(static function (array $item): array {
            unset($item['sort_ts'], $item['sort_id']);

            return $item;
        }, $items);
    }

    /**
     * @return array{
     *     title: string,
     *     url: string,
     *     guid: string,
     *     description: string,
     *     excerpt: string,
     *     author: string,
     *     date: string,
     *     date_display: string,
     *     kind: string,
     *     kind_label: string,
     *     sort_ts: int,
     *     sort_id: int
     * }
     */
    private function item(
        string $kind,
        string $kindLabel,
        string $title,
        string $path,
        string $siteUrl,
        bool $forXml,
        string $description,
        string $author,
        ?Carbon $date,
    ): array {
        $absoluteUrl = $siteUrl . $path;

        return [
            'title' => $title,
            'url' => $forXml ? $absoluteUrl : $path,
            'guid' => $absoluteUrl,
            'description' => $description,
            'excerpt' => $description,
            'author' => $author,
            'date' => $date?->toRssString() ?? date(DATE_RSS),
            'date_display' => $date?->format('d.m.Y') ?? '',
            'kind' => $kind,
            'kind_label' => $kindLabel,
            'sort_ts' => $date?->getTimestamp() ?? 0,
            'sort_id' => crc32($absoluteUrl),
        ];
    }
}
