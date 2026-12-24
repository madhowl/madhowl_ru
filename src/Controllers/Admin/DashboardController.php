<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Filters\DashboardFilter;
use App\Models\AdminAction;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookStatus;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Services\AdminActionService;
use App\Services\AuthService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class DashboardController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        private readonly CategoryRepository $categoryRepository,
        private readonly TagRepository $tagRepository,
        private readonly ViewService $viewService,
        private readonly AdminActionService $adminActionService,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->authService->user();
        $isAdmin = $user?->isAdmin() ?? false;
        $currentUserId = $user !== null ? (int) $user->id : 0;
        $filter = DashboardFilter::fromQuery($request->getQueryParams(), $isAdmin);
        $range = $filter->range;
        $scope = $filter->scope;
        $authorId = $filter->authorId($currentUserId);

        $latest = $this->articleRepository->findLatestForAdmin(6, $authorId);
        $drafts = $this->articleRepository->findLatestDrafts(4, $authorId);
        $scheduledArticles = $this->articleRepository->findScheduledForAdmin(5, $authorId);
        $scheduledBooks = $this->bookRepository->findScheduledForAdmin(5, $authorId);
        $viewStats = $this->viewService->dashboardStats(
            $range,
            $range,
            10,
            $authorId,
            $filter->viewTarget(),
        );

        $posts = $latest->map(static function (Article $article): array {
            $status = $article->status;
            $statusValue = $status instanceof ArticleStatus ? $status->value : (string) $status;
            $scheduled = $article->isScheduled();
            $category = $article->categories->first();

            return [
                'title' => (string) $article->title,
                'url' => $article->isLive()
                    ? '/post/' . $article->slug
                    : '/admin/articles/' . $article->id . '/edit',
                'status' => $scheduled ? 'scheduled' : $statusValue,
                'date' => $scheduled
                    ? ($article->published_at?->format('d.m.Y') ?? '')
                    : ($article->created_at?->format('d.m.Y') ?? ''),
                'date_iso' => $scheduled
                    ? ($article->published_at?->format('Y-m-d') ?? '')
                    : ($article->created_at?->format('Y-m-d') ?? ''),
                'category' => $category->name ?? 'Без категории',
            ];
        })->all();

        $draftItems = $drafts->map(static fn(Article $article): array => [
            'title' => (string) $article->title,
            'url' => '/admin/articles/' . $article->id . '/edit',
            'date' => $article->updated_at?->format('d.m.Y') ?? '',
        ])->all();

        $scheduledArticleItems = $scheduledArticles->map(static fn(Article $article): array => [
            'title' => (string) $article->title,
            'url' => '/admin/articles/' . $article->id . '/edit',
            'date' => $article->published_at?->format('d.m.Y H:i') ?? '',
        ])->all();

        $scheduledBookItems = $scheduledBooks->map(static fn(Book $book): array => [
            'title' => (string) $book->title,
            'url' => '/admin/books/' . $book->id . '/edit',
            'date' => $book->published_at?->format('d.m.Y H:i') ?? '',
        ])->all();

        $activity = $this->articleRepository->publicationCountsByDay($range, $authorId);
        $activityTotal = array_sum(array_column($activity, 'count'));
        $now = Carbon::now();
        $periodStart = $now->copy()->subDays($range - 1)->startOfDay();
        $activityPrevious = $this->articleRepository->countCreatedBetween(
            $periodStart->copy()->subDays($range),
            $periodStart->copy()->subDay()->endOfDay(),
            $authorId,
        );
        $activityDelta = ViewService::deltaPercent($activityTotal, $activityPrevious);

        $rangeLinks = [];

        foreach (DashboardFilter::RANGE_OPTIONS as $days) {
            $rangeLinks[] = [
                'value' => $days,
                'label' => $days . ' дней',
                'url' => $this->dashboardUrl($filter->toQuery(['range' => $days])),
                'active' => $days === $range,
            ];
        }

        $scopeLinks = [];

        if ($isAdmin) {
            foreach ([DashboardFilter::SCOPE_ALL => 'Все', DashboardFilter::SCOPE_MINE => 'Мои'] as $value => $label) {
                $scopeLinks[] = [
                    'value' => $value,
                    'label' => $label,
                    'url' => $this->dashboardUrl($filter->toQuery(['scope' => $value])),
                    'active' => $value === $scope,
                ];
            }
        }

        $typeLabels = [
            'all' => 'Все',
            'article' => 'Статьи',
            'book' => 'Книги',
            'chapter' => 'Главы',
        ];
        $typeLinks = [];

        foreach ($typeLabels as $value => $label) {
            $typeLinks[] = [
                'value' => $value,
                'label' => $label,
                'url' => $this->dashboardUrl($filter->toQuery(['type' => $value])),
                'active' => $value === $filter->type,
            ];
        }

        $recentActions = $this->adminActionService
            ->recent(8, $scope === 'mine' && $currentUserId > 0 ? $currentUserId : null)
            ->map(static fn(AdminAction $entry): array => [
                'id' => (int) $entry->id,
                'action' => (string) $entry->action,
                'action_label' => AdminActionService::describe((string) $entry->action),
                'label' => $entry->label !== null ? (string) $entry->label : '',
                'entity_label' => AdminActionService::describeEntity($entry->entity_type),
                'entity_id' => $entry->entity_id !== null ? (int) $entry->entity_id : null,
                'user_name' => (string) $entry->user_name,
                'date' => $entry->created_at?->format('d.m.Y H:i') ?? '',
                'date_iso' => $entry->created_at?->format('Y-m-d\TH:i:s') ?? '',
            ])
            ->all();

        return $this->adminView('pages/admin/dashboard.html.twig', [
            'active_nav' => 'dashboard',
            'page_title' => 'Панель управления',
            'page_subtitle' => 'Обзор блога и последние изменения',
            'scope' => $scope,
            'is_admin' => $isAdmin,
            'can_view_audit' => $isAdmin,
            'activity' => $activity,
            'activity_max' => max(1, max(array_column($activity, 'count'))),
            'activity_total' => $activityTotal,
            'activity_previous' => $activityPrevious,
            'activity_delta' => $activityDelta,
            'range' => $range,
            'type' => $filter->type,
            'range_links' => $rangeLinks,
            'scope_links' => $scopeLinks,
            'type_links' => $typeLinks,
            'attention' => $this->attentionItems($authorId, $scope),
            'recent_actions' => $recentActions,
            'stats' => [
                [
                    'label' => 'Всего статей',
                    'value' => $this->articleRepository->countAll($authorId),
                    'icon' => 'bi-file-earmark-text',
                    'href' => '/admin/articles',
                ],
                [
                    'label' => 'Статей опубликовано',
                    'value' => $this->articleRepository->countPublished($authorId),
                    'icon' => 'bi-check-circle',
                    'href' => '/admin/articles',
                ],
                [
                    'label' => 'Статей в черновиках',
                    'value' => $this->articleRepository->countByStatus(ArticleStatus::Draft, $authorId),
                    'icon' => 'bi-pencil-square',
                    'href' => '/admin/articles?status=draft',
                ],
                [
                    'label' => 'Категории',
                    'value' => $this->categoryRepository->count(),
                    'icon' => 'bi-folder2-open',
                    'href' => '/admin/categories',
                ],
                [
                    'label' => 'Всего книг',
                    'value' => $this->bookRepository->countAll($authorId),
                    'icon' => 'bi-book',
                    'href' => '/admin/books',
                ],
                [
                    'label' => 'Книг опубликовано',
                    'value' => $this->bookRepository->countPublished($authorId),
                    'icon' => 'bi-check-circle',
                    'href' => '/admin/books?status=published',
                ],
                [
                    'label' => 'Книг в черновиках',
                    'value' => $this->bookRepository->countByStatus(BookStatus::Draft, $authorId),
                    'icon' => 'bi-pencil-square',
                    'href' => '/admin/books?status=draft',
                ],
                [
                    'label' => 'Глав в книгах',
                    'value' => $this->bookRepository->countChapters($authorId),
                    'icon' => 'bi-list-ol',
                    'href' => '/admin/books',
                ],
                [
                    'label' => 'Всего просмотров',
                    'value' => $viewStats['total'],
                    'icon' => 'bi-eye',
                    'href' => '#views',
                ],
                [
                    'label' => 'Просмотров за ' . $range . ' дней',
                    'value' => $viewStats['period'],
                    'icon' => 'bi-bar-chart',
                    'href' => '#views',
                ],
                [
                    'label' => 'Просмотры книг',
                    'value' => $viewStats['by_target'][ViewTarget::Book->value] ?? 0,
                    'icon' => 'bi-eye',
                    'href' => '#views',
                ],
                [
                    'label' => 'Просмотры глав',
                    'value' => $viewStats['by_target'][ViewTarget::Chapter->value] ?? 0,
                    'icon' => 'bi-bar-chart',
                    'href' => '#views',
                ],
            ],
            'posts' => $posts,
            'drafts' => $draftItems,
            'scheduled_articles' => $scheduledArticleItems,
            'scheduled_books' => $scheduledBookItems,
            'tags_count' => $this->tagRepository->count(),
            'view_stats' => $viewStats,
        ]);
    }

    private function dashboardUrl(array $params): string
    {
        return '/admin' . ($params === [] ? '' : '?' . http_build_query($params));
    }

    /**
     * @return list<array{key: string, label: string, description: string, count: int, href: string, severity: string}>
     */
    private function attentionItems(?int $authorId, string $scope): array
    {
        $items = [];
        $add = static function (
            string $key,
            string $label,
            string $description,
            int $count,
            string $href,
            string $severity = 'warning',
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
            ];
        };

        $add(
            'stale_article_drafts',
            'Старые черновики статей',
            'Не обновлялись более 14 дней',
            $this->articleRepository->countStaleDrafts(14, $authorId),
            '/admin/articles?status=draft',
        );
        $add(
            'stale_book_drafts',
            'Старые черновики книг',
            'Не обновлялись более 14 дней',
            $this->bookRepository->countStaleDrafts(14, $authorId),
            '/admin/books?status=draft',
        );
        $add(
            'overdue_articles',
            'Просроченные статьи',
            'Дата публикации прошла, а статья не опубликована',
            $this->articleRepository->countOverdueScheduled($authorId),
            '/admin/articles?status=draft',
            'danger',
        );
        $add(
            'overdue_books',
            'Просроченные книги',
            'Дата публикации прошла, а книга не опубликована',
            $this->bookRepository->countOverdueScheduled($authorId),
            '/admin/books?status=draft',
            'danger',
        );
        $add(
            'articles_without_category',
            'Статьи без категории',
            'Опубликованные статьи без категории',
            $this->articleRepository->countPublishedWithoutCategory($authorId),
            '/admin/articles?status=published',
        );
        $add(
            'articles_without_cover',
            'Статьи без обложки',
            'Опубликованные статьи без обложки',
            $this->articleRepository->countPublishedWithoutCover($authorId),
            '/admin/articles?status=published',
        );
        $add(
            'articles_without_excerpt',
            'Статьи без описания',
            'Опубликованные статьи без краткого описания',
            $this->articleRepository->countPublishedWithoutExcerpt($authorId),
            '/admin/articles?status=published',
        );
        $add(
            'books_without_chapters',
            'Книги без активных глав',
            'Опубликованные книги без глав',
            $this->bookRepository->countPublishedWithoutChapters($authorId),
            '/admin/books?status=published',
            'danger',
        );

        if ($scope === 'all' && $authorId === null) {
            $add(
                'empty_categories',
                'Пустые категории',
                'Категории без статей',
                $this->categoryRepository->countEmpty(),
                '/admin/categories',
            );
            $add(
                'empty_tags',
                'Пустые теги',
                'Теги без статей',
                $this->tagRepository->countEmpty(),
                '/admin/tags',
            );
        }

        return $items;
    }
}
