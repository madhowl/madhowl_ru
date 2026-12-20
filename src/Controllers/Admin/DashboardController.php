<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookStatus;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Services\ViewService;
use Psr\Http\Message\ResponseInterface;

final class DashboardController extends AbstractAdminController
{
    public function __construct(
        \App\Services\AuthService $authService,
        \App\Core\Flash $flash,
        \App\Views\FrontView $frontView,
        private readonly ArticleRepository $articleRepository,
        private readonly BookRepository $bookRepository,
        private readonly CategoryRepository $categoryRepository,
        private readonly TagRepository $tagRepository,
        private readonly ViewService $viewService,
    ) {
        parent::__construct($authService, $flash, $frontView);
    }

    public function index(): ResponseInterface
    {
        $latest = $this->articleRepository->findLatestForAdmin(6);
        $drafts = $this->articleRepository->findLatestDrafts(4);
        $scheduledArticles = $this->articleRepository->findScheduledForAdmin(5);
        $scheduledBooks = $this->bookRepository->findScheduledForAdmin(5);
        $viewStats = $this->viewService->dashboardStats();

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

        $activity = $this->articleRepository->publicationCountsByDay(14);

        return $this->adminView('pages/admin/dashboard.html.twig', [
            'active_nav' => 'dashboard',
            'page_title' => 'Панель управления',
            'page_subtitle' => 'Обзор блога и последние изменения',
            'activity' => $activity,
            'activity_max' => max(1, max(array_column($activity, 'count'))),
            'activity_total' => array_sum(array_column($activity, 'count')),
            'stats' => [
                [
                    'label' => 'Всего статей',
                    'value' => $this->articleRepository->countAll(),
                    'icon' => 'bi-file-earmark-text',
                    'href' => '/admin/articles',
                ],
                [
                    'label' => 'Статей опубликовано',
                    'value' => $this->articleRepository->countPublished(),
                    'icon' => 'bi-check-circle',
                    'href' => '/admin/articles',
                ],
                [
                    'label' => 'Статей в черновиках',
                    'value' => $this->articleRepository->countByStatus(ArticleStatus::Draft),
                    'icon' => 'bi-pencil-square',
                    'href' => '/admin/articles?status=draft',
                ],
                [
                    'label' => 'Категории',
                    'value' => $this->categoryRepository->findAll()->count(),
                    'icon' => 'bi-folder2-open',
                    'href' => '/admin/categories',
                ],
                [
                    'label' => 'Всего книг',
                    'value' => $this->bookRepository->countAll(),
                    'icon' => 'bi-book',
                    'href' => '/admin/books',
                ],
                [
                    'label' => 'Книг опубликовано',
                    'value' => $this->bookRepository->countPublished(),
                    'icon' => 'bi-check-circle',
                    'href' => '/admin/books?status=published',
                ],
                [
                    'label' => 'Книг в черновиках',
                    'value' => $this->bookRepository->countByStatus(BookStatus::Draft),
                    'icon' => 'bi-pencil-square',
                    'href' => '/admin/books?status=draft',
                ],
                [
                    'label' => 'Глав в книгах',
                    'value' => $this->bookRepository->countChapters(),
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
                    'label' => 'Просмотров за 30 дней',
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
            'tags_count' => $this->tagRepository->findAll()->count(),
            'view_stats' => $viewStats,
        ]);
    }
}
