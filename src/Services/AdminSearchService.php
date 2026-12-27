<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Category;
use App\Models\Page;
use App\Models\Tag;
use App\Repositories\AdminSearchRepository;

final class AdminSearchService
{
    public const DEFAULT_LIMIT = 20;
    private const MAX_QUERY_LENGTH = 100;

    public function __construct(
        private readonly AdminSearchRepository $repository,
        private readonly CategoryService $categoryService,
    ) {}

    /**
     * @return array{
     *     query: string,
     *     total: int,
     *     has_more: bool,
     *     groups: list<array{
     *         key: string,
     *         label: string,
     *         icon: string,
     *         items: list<array{
     *             title: string,
     *             meta: string,
     *             status_label: string,
     *             status_class: string,
     *             edit_url: string,
     *             view_url: string|null,
     *             view_label: string
     *         }>,
     *         has_more: bool
     *     }>
     * }
     */
    public function search(string $query, int $limit = self::DEFAULT_LIMIT): array
    {
        $term = $this->normalizeQuery($query);
        $limit = max(1, $limit);

        if ($term === '') {
            return [
                'query' => '',
                'total' => 0,
                'has_more' => false,
                'groups' => $this->emptyGroups(),
            ];
        }

        $fetchLimit = $limit + 1;

        $articles = $this->repository->searchArticles($term, $fetchLimit);
        $books = $this->repository->searchBooks($term, $fetchLimit);
        $chapters = $this->repository->searchChapters($term, $fetchLimit);
        $pages = $this->repository->searchPages($term, $fetchLimit);
        $categories = $this->repository->searchCategories($term, $fetchLimit);
        $tags = $this->repository->searchTags($term, $fetchLimit);

        $groups = [
            $this->buildGroup(
                'articles',
                'Статьи',
                'bi-file-earmark-text',
                $articles,
                $limit,
                fn(Article $article): array => $this->articleItem($article),
            ),
            $this->buildGroup(
                'books',
                'Книги',
                'bi-book',
                $books,
                $limit,
                fn(Book $book): array => $this->bookItem($book),
            ),
            $this->buildGroup(
                'chapters',
                'Главы',
                'bi-list-ol',
                $chapters,
                $limit,
                fn(BookChapter $chapter): array => $this->chapterItem($chapter),
            ),
            $this->buildGroup(
                'pages',
                'Страницы',
                'bi-file-earmark-richtext',
                $pages,
                $limit,
                fn(Page $page): array => $this->pageItem($page),
            ),
            $this->buildGroup(
                'categories',
                'Категории',
                'bi-folder2-open',
                $categories,
                $limit,
                fn(Category $category): array => $this->categoryItem($category),
            ),
            $this->buildGroup(
                'tags',
                'Теги',
                'bi-tags',
                $tags,
                $limit,
                fn(Tag $tag): array => $this->tagItem($tag),
            ),
        ];

        $total = 0;
        $hasMore = false;

        foreach ($groups as $group) {
            $total += count($group['items']);
            $hasMore = $hasMore || $group['has_more'];
        }

        return [
            'query' => $term,
            'total' => $total,
            'has_more' => $hasMore,
            'groups' => $groups,
        ];
    }

    private function normalizeQuery(string $query): string
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', $query));

        return mb_substr($query, 0, self::MAX_QUERY_LENGTH);
    }

    /**
     * @template T of object
     * @param iterable<int|string, T> $collection
     * @param callable(T): array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * } $mapper
     * @return array{
     *     key: string,
     *     label: string,
     *     icon: string,
     *     items: list<array{
     *         title: string,
     *         meta: string,
     *         status_label: string,
     *         status_class: string,
     *         edit_url: string,
     *         view_url: string|null,
     *         view_label: string
     *     }>,
     *     has_more: bool
     * }
     */
    private function buildGroup(
        string $key,
        string $label,
        string $icon,
        iterable $collection,
        int $limit,
        callable $mapper,
    ): array {
        $items = [];
        $hasMore = false;

        foreach ($collection as $model) {
            if (count($items) >= $limit) {
                $hasMore = true;
                break;
            }

            $items[] = $mapper($model);
        }

        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'items' => $items,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     icon: string,
     *     items: list<array{
     *         title: string,
     *         meta: string,
     *         status_label: string,
     *         status_class: string,
     *         edit_url: string,
     *         view_url: string|null,
     *         view_label: string
     *     }>,
     *     has_more: bool
     * }>
     */
    private function emptyGroups(): array
    {
        $definitions = [
            ['articles', 'Статьи', 'bi-file-earmark-text'],
            ['books', 'Книги', 'bi-book'],
            ['chapters', 'Главы', 'bi-list-ol'],
            ['pages', 'Страницы', 'bi-file-earmark-richtext'],
            ['categories', 'Категории', 'bi-folder2-open'],
            ['tags', 'Теги', 'bi-tags'],
        ];

        return array_map(
            static fn(array $definition): array => [
                'key' => $definition[0],
                'label' => $definition[1],
                'icon' => $definition[2],
                'items' => [],
                'has_more' => false,
            ],
            $definitions,
        );
    }

    /**
     * @return array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * }
     */
    private function articleItem(Article $article): array
    {
        $trashed = $article->trashed();
        $live = !$trashed && $article->isLive();
        $badge = $trashed
            ? ['label' => 'В корзине', 'class' => 'danger']
            : $this->articleStatusBadge($article);

        if ($trashed) {
            $viewUrl = null;
            $viewLabel = '';
        } elseif ($live) {
            $viewUrl = '/post/' . $article->slug;
            $viewLabel = 'Открыть';
        } else {
            $viewUrl = '/admin/articles/' . $article->id . '/preview';
            $viewLabel = 'Предпросмотр';
        }

        return [
            'title' => (string) $article->title,
            'meta' => (string) $article->slug,
            'status_label' => $badge['label'],
            'status_class' => $badge['class'],
            'edit_url' => '/admin/articles/' . $article->id . '/edit',
            'view_url' => $viewUrl,
            'view_label' => $viewLabel,
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * }
     */
    private function bookItem(Book $book): array
    {
        $trashed = $book->trashed();
        $live = !$trashed && $book->isLive();
        $type = $book->type instanceof BookType ? $book->type : BookType::Book;
        $badge = $trashed
            ? ['label' => 'В корзине', 'class' => 'danger']
            : $this->bookStatusBadge($book);

        if ($trashed) {
            $viewUrl = null;
            $viewLabel = '';
        } elseif ($live) {
            $viewUrl = '/books/' . $book->slug;
            $viewLabel = 'Открыть';
        } else {
            $viewUrl = '/admin/books/' . $book->id . '/preview';
            $viewLabel = 'Предпросмотр';
        }

        return [
            'title' => (string) $book->title,
            'meta' => $type->label() . ' · ' . $book->slug,
            'status_label' => $badge['label'],
            'status_class' => $badge['class'],
            'edit_url' => '/admin/books/' . $book->id . '/edit',
            'view_url' => $viewUrl,
            'view_label' => $viewLabel,
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * }
     */
    private function chapterItem(BookChapter $chapter): array
    {
        $book = $chapter->book;
        $bookTrashed = $book !== null && $book->trashed();
        $trashed = $chapter->trashed() || $bookTrashed;
        $meta = $book !== null
            ? $book->title . ' · ' . $chapter->slug
            : (string) $chapter->slug;

        if ($trashed) {
            $badge = ['label' => 'В корзине', 'class' => 'danger'];
            $viewUrl = null;
            $viewLabel = '';
        } elseif ($book === null) {
            $badge = ['label' => 'Без книги', 'class' => 'secondary'];
            $viewUrl = null;
            $viewLabel = '';
        } elseif ($book->isLive()) {
            $badge = ['label' => 'Опубликована', 'class' => 'success'];
            $viewUrl = '/books/' . $book->slug . '/chapters/' . $chapter->slug;
            $viewLabel = 'Открыть';
        } else {
            $badge = $this->bookStatusBadge($book);
            $viewUrl = '/admin/books/' . $chapter->book_id . '/chapters/' . $chapter->id . '/preview';
            $viewLabel = 'Предпросмотр';
        }

        return [
            'title' => (string) $chapter->title,
            'meta' => (string) $meta,
            'status_label' => $badge['label'],
            'status_class' => $badge['class'],
            'edit_url' => '/admin/books/' . $chapter->book_id . '/chapters/' . $chapter->id . '/edit',
            'view_url' => $viewUrl,
            'view_label' => $viewLabel,
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * }
     */
    private function pageItem(Page $page): array
    {
        $trashed = $page->trashed();

        return [
            'title' => (string) $page->title,
            'meta' => (string) $page->slug,
            'status_label' => $trashed ? 'В корзине' : 'Опубликована',
            'status_class' => $trashed ? 'danger' : 'success',
            'edit_url' => '/admin/pages/' . $page->id . '/edit',
            'view_url' => $trashed ? null : '/pages/' . $page->slug,
            'view_label' => $trashed ? '' : 'Открыть',
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * }
     */
    private function categoryItem(Category $category): array
    {
        return [
            'title' => (string) $category->name,
            'meta' => (string) $category->slug,
            'status_label' => 'Активна',
            'status_class' => 'success',
            'edit_url' => '/admin/categories/' . $category->id . '/edit',
            'view_url' => $this->categoryService->buildUrl($category),
            'view_label' => 'Открыть',
        ];
    }

    /**
     * @return array{
     *     title: string,
     *     meta: string,
     *     status_label: string,
     *     status_class: string,
     *     edit_url: string,
     *     view_url: string|null,
     *     view_label: string
     * }
     */
    private function tagItem(Tag $tag): array
    {
        return [
            'title' => (string) $tag->name,
            'meta' => (string) $tag->slug,
            'status_label' => 'Активен',
            'status_class' => 'success',
            'edit_url' => '/admin/tags/' . $tag->id . '/edit',
            'view_url' => '/tags/' . $tag->slug,
            'view_label' => 'Открыть',
        ];
    }

    /**
     * @return array{label: string, class: string}
     */
    private function articleStatusBadge(Article $article): array
    {
        if ($article->isScheduled()) {
            return ['label' => 'Запланирована', 'class' => 'warning'];
        }

        $status = $article->status;
        $value = $status instanceof ArticleStatus ? $status->value : (string) $status;

        return match ($value) {
            ArticleStatus::Published->value => ['label' => 'Опубликовано', 'class' => 'success'],
            ArticleStatus::Draft->value => ['label' => 'Черновик', 'class' => 'secondary'],
            default => ['label' => 'Архив', 'class' => 'secondary'],
        };
    }

    /**
     * @return array{label: string, class: string}
     */
    private function bookStatusBadge(Book $book): array
    {
        if ($book->isScheduled()) {
            return ['label' => 'Запланирована', 'class' => 'warning'];
        }

        $status = $book->status;
        $value = $status instanceof BookStatus ? $status->value : (string) $status;

        return match ($value) {
            BookStatus::Published->value => ['label' => 'Опубликовано', 'class' => 'success'],
            BookStatus::Draft->value => ['label' => 'Черновик', 'class' => 'secondary'],
            default => ['label' => 'Архив', 'class' => 'secondary'],
        };
    }
}
