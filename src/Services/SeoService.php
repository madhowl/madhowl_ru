<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use Psr\Http\Message\ServerRequestInterface;

final class SeoService
{
    /**
     * @param array<string, mixed>|SettingsService $siteConfig
     */
    public function __construct(
        private readonly array|SettingsService $siteConfig,
    ) {}

    /**
     * Формирует метаданные страницы: canonical, Open Graph/Twitter и JSON-LD.
     *
     * @param array<int, array{label: string, url?: string}> $breadcrumbs
     * @return array{
     *     title: string,
     *     description: string,
     *     canonical: string,
     *     image: string,
     *     image_alt: string,
     *     type: string,
     *     schemas: array<int, array<string, mixed>>
     * }
     */
    public function forPage(
        ServerRequestInterface $request,
        string $title,
        string $description,
        ?string $imagePath = null,
        string $type = 'website',
        array $breadcrumbs = [],
    ): array {
        $canonical = $this->canonical($request);
        $description = $this->normalizeDescription($description);

        $schemas = [$this->websiteSchema($request)];
        $breadcrumbSchema = $this->breadcrumbSchema($request, $breadcrumbs, $canonical);

        if ($breadcrumbSchema !== null) {
            $schemas[] = $breadcrumbSchema;
        }

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'image' => $this->image($request, $imagePath),
            'image_alt' => $title,
            'type' => $type,
            'schemas' => $schemas,
        ];
    }

    /**
     * Метаданные статьи вместе со схемой Article.
     *
     * @param array<int, array{label: string, url?: string}> $breadcrumbs
     * @return array{
     *     title: string,
     *     description: string,
     *     canonical: string,
     *     image: string,
     *     image_alt: string,
     *     type: string,
     *     schemas: array<int, array<string, mixed>>
     * }
     */
    public function forArticle(
        ServerRequestInterface $request,
        Article $article,
        array $breadcrumbs = [],
    ): array {
        $excerpt = trim((string) ($article->excerpt ?? ''));
        $description = $excerpt !== ''
            ? $excerpt
            : mb_substr(trim(strip_tags((string) $article->content)), 0, 200);

        $meta = $this->forPage(
            $request,
            $this->title((string) $article->title),
            $description,
            $article->image,
            'article',
            $breadcrumbs,
        );

        $meta['schemas'][] = $this->articleSchema(
            $request,
            $article,
            $meta['canonical'],
            $meta['image'],
            $meta['description'],
        );

        return $meta;
    }

    /**
     * Метаданные книги вместе со схемой Book.
     *
     * @param array<int, array{label: string, url?: string}> $breadcrumbs
     * @return array{
     *     title: string,
     *     description: string,
     *     canonical: string,
     *     image: string,
     *     image_alt: string,
     *     type: string,
     *     schemas: array<int, array<string, mixed>>
     * }
     */
    public function forBook(
        ServerRequestInterface $request,
        Book $book,
        array $breadcrumbs = [],
    ): array {
        $description = '';

        foreach ([$book->annotation, $book->subtitle, $book->meta_description] as $candidate) {
            $text = trim(strip_tags((string) ($candidate ?? '')));

            if ($text !== '') {
                $description = mb_substr($text, 0, 200);
                break;
            }
        }

        $meta = $this->forPage(
            $request,
            $this->title((string) $book->title),
            $description,
            $book->cover_path,
            'book',
            $breadcrumbs,
        );

        $meta['schemas'][] = $this->bookSchema(
            $request,
            $book,
            $meta['canonical'],
            $meta['image'],
            $meta['description'],
        );

        return $meta;
    }

    /**
     * Метаданные главы книги вместе со схемой Chapter.
     *
     * @param array<int, array{label: string, url?: string}> $breadcrumbs
     * @return array{
     *     title: string,
     *     description: string,
     *     canonical: string,
     *     image: string,
     *     image_alt: string,
     *     type: string,
     *     schemas: array<int, array<string, mixed>>
     * }
     */
    public function forBookChapter(
        ServerRequestInterface $request,
        Book $book,
        BookChapter $chapter,
        array $breadcrumbs = [],
    ): array {
        $description = mb_substr(trim(strip_tags((string) ($chapter->content ?? ''))), 0, 200);

        $meta = $this->forPage(
            $request,
            $this->title((string) $chapter->title),
            $description,
            $book->cover_path,
            'article',
            $breadcrumbs,
        );

        $meta['schemas'][] = $this->bookChapterSchema(
            $request,
            $book,
            $chapter,
            $meta['canonical'],
            $meta['description'],
        );

        return $meta;
    }

    public function title(string $pageTitle): string
    {
        $pageTitle = trim($pageTitle);

        if ($pageTitle === '') {
            return $this->siteName();
        }

        return $this->siteName() . ' — ' . $pageTitle;
    }

    public function siteDescription(): string
    {
        return (string) ($this->siteConfig()['description'] ?? '');
    }

    /**
     * Абсолютный адрес текущей страницы без служебных query-параметров.
     */
    public function canonical(ServerRequestInterface $request): string
    {
        $path = $request->getUri()->getPath();
        $path = $path === '' ? '/' : $path;
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $suffix = $page > 1 ? '?page=' . $page : '';

        return $this->baseUrl($request) . $path . $suffix;
    }

    public function absoluteUrl(ServerRequestInterface $request, string $path): string
    {
        if ($this->isAbsoluteUrl($path)) {
            return $path;
        }

        return $this->baseUrl($request) . '/' . ltrim($path, '/');
    }

    public function baseUrl(ServerRequestInterface $request): string
    {
        $configured = rtrim((string) ($this->siteConfig()['url'] ?? ''), '/');

        if ($configured !== '') {
            return $configured;
        }

        $uri = $request->getUri();
        $authority = $uri->getAuthority();

        if ($authority !== '') {
            return $uri->getScheme() . '://' . $authority;
        }

        return 'http://localhost';
    }

    /**
     * Абсолютный URL изображения с учётом assets_base и CDN.
     */
    public function image(ServerRequestInterface $request, ?string $path): string
    {
        $path = trim((string) $path);

        if ($path === '') {
            $path = 'images/default-cover.jpg';
        }

        if ($this->isAbsoluteUrl($path)) {
            return $path;
        }

        $assetsBase = rtrim((string) ($this->siteConfig()['assets_base'] ?? ''), '/');
        $relative = ltrim($assetsBase . '/' . ltrim($path, '/'), '/');

        if ($this->isAbsoluteUrl($relative)) {
            return $relative;
        }

        return $this->baseUrl($request) . '/' . $relative;
    }

    private function siteName(): string
    {
        return (string) ($this->siteConfig()['name'] ?? 'MADHOWL');
    }

    private function siteAuthor(): string
    {
        return (string) ($this->siteConfig()['author'] ?? $this->siteName());
    }

    /**
     * @return array<string, mixed>
     */
    private function siteConfig(): array
    {
        return $this->siteConfig instanceof SettingsService
            ? $this->siteConfig->site()
            : $this->siteConfig;
    }

    private function normalizeDescription(string $description): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($description)));

        if ($text === '') {
            return $this->siteDescription();
        }

        if (mb_strlen($text) <= 160) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, 157)) . '…';
    }

    /**
     * @return array<string, mixed>
     */
    private function websiteSchema(ServerRequestInterface $request): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => $this->siteName(),
            'url' => $this->baseUrl($request),
            'description' => $this->siteDescription(),
            'inLanguage' => 'ru',
            'publisher' => $this->publisherSchema($request),
        ];
    }

    /**
     * @param array<int, array{label: string, url?: string}> $breadcrumbs
     * @return array<string, mixed>|null
     */
    private function breadcrumbSchema(
        ServerRequestInterface $request,
        array $breadcrumbs,
        string $canonical,
    ): ?array {
        if (count($breadcrumbs) < 2) {
            return null;
        }

        $items = [];

        foreach (array_values($breadcrumbs) as $index => $breadcrumb) {
            $url = $breadcrumb['url'] ?? null;

            $items[] = [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $breadcrumb['label'],
                'item' => $url !== null ? $this->absoluteUrl($request, $url) : $canonical,
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function articleSchema(
        ServerRequestInterface $request,
        Article $article,
        string $canonical,
        string $image,
        string $description,
    ): array {
        $published = $article->published_at ?? $article->created_at;
        $modified = $article->updated_at ?? $published;

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $canonical,
            ],
            'headline' => (string) $article->title,
            'description' => $description,
            'image' => [$image],
            'author' => [
                '@type' => 'Person',
                'name' => (string) ($article->author->name ?? $this->siteAuthor()),
            ],
            'publisher' => $this->publisherSchema($request),
        ];

        if ($published !== null) {
            $schema['datePublished'] = $published->toIso8601String();
        }

        if ($modified !== null) {
            $schema['dateModified'] = $modified->toIso8601String();
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function bookSchema(
        ServerRequestInterface $request,
        Book $book,
        string $canonical,
        string $image,
        string $description,
    ): array {
        $published = $book->published_at ?? $book->created_at;
        $modified = $book->updated_at ?? $published;

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Book',
            '@id' => $canonical . '#book',
            'name' => (string) $book->title,
            'url' => $canonical,
            'description' => $description,
            'image' => [$image],
            'bookFormat' => 'https://schema.org/EBook',
            'inLanguage' => 'ru',
            'author' => [
                '@type' => 'Person',
                'name' => (string) ($book->author->name ?? $this->siteAuthor()),
            ],
            'publisher' => $this->publisherSchema($request),
        ];

        if ($book->subtitle !== null && trim($book->subtitle) !== '') {
            $schema['alternativeHeadline'] = (string) $book->subtitle;
        }

        if ($published !== null) {
            $schema['datePublished'] = $published->toIso8601String();
        }

        if ($modified !== null) {
            $schema['dateModified'] = $modified->toIso8601String();
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function bookChapterSchema(
        ServerRequestInterface $request,
        Book $book,
        BookChapter $chapter,
        string $canonical,
        string $description,
    ): array {
        $published = $book->published_at ?? $book->created_at;
        $modified = $chapter->updated_at ?? $chapter->created_at ?? $published;

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Chapter',
            'name' => (string) $chapter->title,
            'url' => $canonical,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $canonical,
            ],
            'description' => $description,
            'inLanguage' => 'ru',
            'author' => [
                '@type' => 'Person',
                'name' => (string) ($book->author->name ?? $this->siteAuthor()),
            ],
            'isPartOf' => [
                '@type' => 'Book',
                'name' => (string) $book->title,
                'url' => $this->absoluteUrl($request, '/books/' . $book->slug),
            ],
            'publisher' => $this->publisherSchema($request),
        ];

        if ($published !== null) {
            $schema['datePublished'] = $published->toIso8601String();
        }

        if ($modified !== null) {
            $schema['dateModified'] = $modified->toIso8601String();
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function publisherSchema(ServerRequestInterface $request): array
    {
        return [
            '@type' => 'Organization',
            'name' => $this->siteName(),
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $this->image($request, 'images/madhowl.png'),
            ],
        ];
    }

    private function isAbsoluteUrl(string $url): bool
    {
        return preg_match('#^https?://#i', $url) === 1;
    }
}
