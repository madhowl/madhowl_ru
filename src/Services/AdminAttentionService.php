<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;

/**
 * Проблемы раздела «Требует внимания» на дашборде и счётчик для шапки админки.
 */
final class AdminAttentionService
{
    public const int STALE_DRAFT_DAYS = 14;

    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        private readonly CategoryRepository $categoryRepository,
        private readonly TagRepository $tagRepository,
    ) {}

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     description: string,
     *     count: int,
     *     href: string,
     *     severity: string,
     *     actions: list<array{label: string, url: string, method: string, icon: string, variant: string, confirm: string}>
     * }>
     */
    public function items(?int $authorId, string $scope): array
    {
        $items = [];
        $add = static function (
            string $key,
            string $label,
            string $description,
            int $count,
            string $href,
            string $severity = 'warning',
            array $actions = [],
        ) use (&$items): void {
            if ($count <= 0) {
                return;
            }

            $items[] = [
                'key' => $key,
                'label' => $label,
                'description' => $description,
                'count' => $count,
                'href' => $href,
                'severity' => $severity,
                'actions' => $actions,
            ];
        };

        $count = $this->articleRepository->countStaleDrafts(self::STALE_DRAFT_DAYS, $authorId);
        $actions = [];

        if ($count > 0) {
            $draft = $this->articleRepository->findStaleDraft(self::STALE_DRAFT_DAYS, $authorId);

            if ($draft !== null) {
                $actions[] = $this->action(
                    'Открыть черновик',
                    '/admin/articles/' . $draft->id . '/edit',
                    'bi-pencil-square',
                    'GET',
                    'primary',
                );
            }
        }

        $actions[] = $this->action('Все черновики', '/admin/articles?status=draft', 'bi-list-ul');
        $add(
            'stale_article_drafts',
            'Старые черновики статей',
            'Не обновлялись более 14 дней',
            $count,
            '/admin/articles?status=draft',
            'warning',
            $actions,
        );

        $count = $this->bookRepository->countStaleDrafts(self::STALE_DRAFT_DAYS, $authorId);
        $actions = [];

        if ($count > 0) {
            $draft = $this->bookRepository->findStaleDraft(self::STALE_DRAFT_DAYS, $authorId);

            if ($draft !== null) {
                $actions[] = $this->action(
                    'Открыть черновик',
                    '/admin/books/' . $draft->id . '/edit',
                    'bi-pencil-square',
                    'GET',
                    'primary',
                );
            }
        }

        $actions[] = $this->action('Все черновики', '/admin/books?status=draft', 'bi-list-ul');
        $add(
            'stale_book_drafts',
            'Старые черновики книг',
            'Не обновлялись более 14 дней',
            $count,
            '/admin/books?status=draft',
            'warning',
            $actions,
        );

        $count = $this->articleRepository->countOverdueScheduled($authorId);
        $actions = [];

        if ($count > 0) {
            $overdue = $this->articleRepository->findOverdueScheduled($authorId);

            if ($overdue !== null) {
                $actions[] = $this->action(
                    'Опубликовать',
                    '/admin/articles/' . $overdue->id . '/publish',
                    'bi-send',
                    'POST',
                    'primary',
                    'Опубликовать статью «' . (string) $overdue->title . '» сейчас?',
                );
            }
        }

        $actions[] = $this->action('Открыть список', '/admin/articles?status=draft', 'bi-list-ul');
        $add(
            'overdue_articles',
            'Просроченные статьи',
            'Дата публикации прошла, а статья не опубликована',
            $count,
            '/admin/articles?status=draft',
            'danger',
            $actions,
        );

        $count = $this->bookRepository->countOverdueScheduled($authorId);
        $actions = [];

        if ($count > 0) {
            $overdue = $this->bookRepository->findOverdueScheduled($authorId);

            if ($overdue !== null) {
                $actions[] = $this->action(
                    'Опубликовать',
                    '/admin/books/' . $overdue->id . '/publish',
                    'bi-send',
                    'POST',
                    'primary',
                    'Опубликовать книгу «' . (string) $overdue->title . '» сейчас?',
                );
            }
        }

        $actions[] = $this->action('Открыть список', '/admin/books?status=draft', 'bi-list-ul');
        $add(
            'overdue_books',
            'Просроченные книги',
            'Дата публикации прошла, а книга не опубликована',
            $count,
            '/admin/books?status=draft',
            'danger',
            $actions,
        );

        $count = $this->articleRepository->countPublishedWithoutCategory($authorId);
        $actions = [];

        if ($count > 0) {
            $article = $this->articleRepository->findPublishedWithoutCategory($authorId);

            if ($article !== null) {
                $actions[] = $this->action(
                    'Открыть статью',
                    '/admin/articles/' . $article->id . '/edit',
                    'bi-pencil-square',
                    'GET',
                    'primary',
                );
            }
        }

        $actions[] = $this->action('Открыть список', '/admin/articles?status=published', 'bi-list-ul');
        $add(
            'articles_without_category',
            'Статьи без категории',
            'Опубликованные статьи без категории',
            $count,
            '/admin/articles?status=published',
            'warning',
            $actions,
        );

        $count = $this->articleRepository->countPublishedWithoutCover($authorId);
        $actions = [];

        if ($count > 0) {
            $article = $this->articleRepository->findPublishedWithoutCover($authorId);

            if ($article !== null) {
                $actions[] = $this->action(
                    'Загрузить обложку',
                    '/admin/articles/' . $article->id . '/edit#cover',
                    'bi-image',
                    'GET',
                    'primary',
                );
            }
        }

        $actions[] = $this->action('Открыть список', '/admin/articles?status=published', 'bi-list-ul');
        $add(
            'articles_without_cover',
            'Статьи без обложки',
            'Опубликованные статьи без обложки',
            $count,
            '/admin/articles?status=published',
            'warning',
            $actions,
        );

        $count = $this->articleRepository->countPublishedWithoutExcerpt($authorId);
        $actions = [];

        if ($count > 0) {
            $article = $this->articleRepository->findPublishedWithoutExcerpt($authorId);

            if ($article !== null) {
                $actions[] = $this->action(
                    'Открыть статью',
                    '/admin/articles/' . $article->id . '/edit',
                    'bi-pencil-square',
                    'GET',
                    'primary',
                );
            }
        }

        $actions[] = $this->action('Открыть список', '/admin/articles?status=published', 'bi-list-ul');
        $add(
            'articles_without_excerpt',
            'Статьи без описания',
            'Опубликованные статьи без краткого описания',
            $count,
            '/admin/articles?status=published',
            'warning',
            $actions,
        );

        $count = $this->bookRepository->countPublishedWithoutChapters($authorId);
        $actions = [];

        if ($count > 0) {
            $book = $this->bookRepository->findPublishedWithoutChapters($authorId);

            if ($book !== null) {
                $actions[] = $this->action(
                    'Добавить главу',
                    '/admin/books/' . $book->id . '/chapters/create',
                    'bi-plus-circle',
                    'GET',
                    'primary',
                );
            }
        }

        $actions[] = $this->action('Открыть список', '/admin/books?status=published', 'bi-list-ul');
        $add(
            'books_without_chapters',
            'Книги без активных глав',
            'Опубликованные книги без глав',
            $count,
            '/admin/books?status=published',
            'danger',
            $actions,
        );

        if ($scope === 'all' && $authorId === null) {
            $add(
                'empty_categories',
                'Пустые категории',
                'Категории без статей',
                $this->categoryRepository->countEmpty(),
                '/admin/categories',
                'warning',
                [$this->action('Открыть категории', '/admin/categories', 'bi-folder2-open', 'GET', 'primary')],
            );
            $add(
                'empty_tags',
                'Пустые теги',
                'Теги без статей',
                $this->tagRepository->countEmpty(),
                '/admin/tags',
                'warning',
                [$this->action('Открыть теги', '/admin/tags', 'bi-tags', 'GET', 'primary')],
            );
        }

        return $items;
    }

    public function totalCount(?int $authorId, string $scope): int
    {
        $counts = [
            $this->articleRepository->countStaleDrafts(self::STALE_DRAFT_DAYS, $authorId),
            $this->bookRepository->countStaleDrafts(self::STALE_DRAFT_DAYS, $authorId),
            $this->articleRepository->countOverdueScheduled($authorId),
            $this->bookRepository->countOverdueScheduled($authorId),
            $this->articleRepository->countPublishedWithoutCategory($authorId),
            $this->articleRepository->countPublishedWithoutCover($authorId),
            $this->articleRepository->countPublishedWithoutExcerpt($authorId),
            $this->bookRepository->countPublishedWithoutChapters($authorId),
        ];

        if ($scope === 'all' && $authorId === null) {
            $counts[] = $this->categoryRepository->countEmpty();
            $counts[] = $this->tagRepository->countEmpty();
        }

        return count(array_filter($counts, static fn(int $count): bool => $count > 0));
    }

    /**
     * @return array{label: string, url: string, method: string, icon: string, variant: string, confirm: string}
     */
    private function action(
        string $label,
        string $url,
        string $icon,
        string $method = 'GET',
        string $variant = 'outline',
        string $confirm = '',
    ): array {
        return [
            'label' => $label,
            'url' => $url,
            'method' => $method,
            'icon' => $icon,
            'variant' => $variant,
            'confirm' => $confirm,
        ];
    }
}
