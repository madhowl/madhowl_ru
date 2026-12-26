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
use App\Models\NotFoundLog;
use App\Models\RedirectRule;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\MediaLibrarySummaryService;
use App\Services\NotFoundLogService;
use App\Services\RedirectService;
use App\Services\SystemCheckHistoryService;
use App\Services\SystemHealthService;
use App\Services\SystemStatusService;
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
        private readonly MediaLibrarySummaryService $mediaLibrarySummaryService,
        private readonly SystemStatusService $systemStatusService,
        private readonly NotFoundLogService $notFoundLogService,
        private readonly RedirectService $redirectService,
        AdminAttentionService $attentionService,
        private readonly SystemCheckHistoryService $systemCheckHistoryService,
        private readonly SystemHealthService $systemHealthService,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActionService, $attentionService);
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
        $mediaSummary = $this->mediaLibrarySummaryService->summary();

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

        $attention = $this->attentionService->items($authorId, $scope);
        $systemOverview = $isAdmin ? $this->systemStatusService->overview() : null;
        $systemSummary = $systemOverview !== null ? $this->systemSummary($systemOverview) : null;
        $systemHealth = $systemOverview !== null ? $this->systemHealthService->evaluate($systemOverview) : null;
        $systemDynamics = $isAdmin ? $this->systemDynamics() : null;
        $notFoundSummary = $isAdmin ? $this->notFoundSummary() : null;
        $redirectSummary = $isAdmin ? $this->redirectSummary() : null;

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
            'attention' => $attention,
            'attention_count' => count($attention),
            'recent_actions' => $recentActions,
            'media_summary' => $mediaSummary,
            'system_summary' => $systemSummary,
            'system_health' => $systemHealth,
            'system_dynamics' => $systemDynamics,
            'not_found_summary' => $notFoundSummary,
            'redirect_summary' => $redirectSummary,
            'stat_groups' => [
                [
                    'key' => 'content',
                    'label' => 'Контент',
                    'description' => 'Статьи, книги и главы',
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
                    ],
                ],
                [
                    'key' => 'audience',
                    'label' => 'Аудитория',
                    'description' => 'Просмотры и динамика за период',
                    'stats' => [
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
                ],
                [
                    'key' => 'structure',
                    'label' => 'Структура',
                    'description' => 'Категории, теги и медиатека',
                    'stats' => [
                        [
                            'label' => 'Категории',
                            'value' => $this->categoryRepository->count(),
                            'icon' => 'bi-folder2-open',
                            'href' => '/admin/categories',
                        ],
                        [
                            'label' => 'Теги',
                            'value' => $this->tagRepository->count(),
                            'icon' => 'bi-tags',
                            'href' => '/admin/tags',
                        ],
                        [
                            'label' => 'Файлы медиатеки',
                            'value' => $mediaSummary['files'],
                            'icon' => 'bi-images',
                            'href' => '/admin/media',
                        ],
                    ],
                ],
            ],
            'posts' => $posts,
            'drafts' => $draftItems,
            'scheduled_articles' => $scheduledArticleItems,
            'scheduled_books' => $scheduledBookItems,
            'view_stats' => $viewStats,
        ]);
    }

    /**
     * @param array<string, mixed> $overview
     * @return array<string, mixed>
     */
    private function systemSummary(array $overview): array
    {
        $logs = is_array($overview['logs'] ?? null) ? $overview['logs'] : [];
        $errors = is_array($logs['errors'] ?? null) ? $logs['errors'] : [];
        $recentErrors = array_slice($errors, 0, 3);
        $database = is_array($overview['database'] ?? null) ? $overview['database'] : [];
        $disk = is_array($overview['disk'] ?? null) ? $overview['disk'] : [];
        $twigCache = is_array($overview['twig_cache'] ?? null) ? $overview['twig_cache'] : [];
        $backups = is_array($overview['backups'] ?? null) ? $overview['backups'] : [];
        $latestBackup = is_array($backups['latest'] ?? null) ? $backups['latest'] : null;
        $backupAgeDays = null;

        if ($latestBackup !== null && is_string($latestBackup['modified_at_iso'] ?? null)) {
            try {
                $ageSeconds = max(
                    0,
                    Carbon::now()->getTimestamp() - Carbon::parse($latestBackup['modified_at_iso'])->getTimestamp(),
                );
                $backupAgeDays = intdiv($ageSeconds, 86400);
            } catch (\Throwable) {
                $backupAgeDays = null;
            }
        }

        $permissionProblems = [];
        $permissions = is_array($overview['permissions'] ?? null) ? $overview['permissions'] : [];

        foreach ($permissions as $permission) {
            if (!is_array($permission) || ($permission['ok'] ?? false) === true) {
                continue;
            }

            $permissionProblems[] = [
                'label' => (string) ($permission['label'] ?? ''),
                'path' => (string) ($permission['path'] ?? ''),
                'status_label' => (string) ($permission['status_label'] ?? 'Недоступно'),
            ];
        }

        $tasks = [];
        $tasksOverview = is_array($overview['tasks'] ?? null) ? $overview['tasks'] : [];

        foreach ($tasksOverview as $task) {
            if (!is_array($task)) {
                continue;
            }

            $tasks[] = [
                'key' => (string) ($task['key'] ?? ''),
                'label' => (string) ($task['label'] ?? ''),
                'status' => (string) ($task['status'] ?? 'never'),
                'status_label' => (string) ($task['status_label'] ?? 'Нет данных'),
                'status_class' => (string) ($task['status_class'] ?? 'secondary'),
                'message' => (string) ($task['message'] ?? ''),
                'finished_at' => (string) ($task['finished_at_formatted'] ?? '—'),
            ];
        }

        return [
            'database' => [
                'driver_label' => (string) ($database['driver_label'] ?? ''),
                'name' => (string) ($database['name'] ?? ''),
                'size' => (string) ($database['size'] ?? 'н/д'),
            ],
            'disk' => $disk,
            'backups' => [
                'files' => (int) ($backups['files'] ?? 0),
                'total_size' => (string) ($backups['total_size'] ?? '0 Б'),
                'latest' => $latestBackup === null ? null : [
                    'name' => (string) ($latestBackup['name'] ?? ''),
                    'size' => (string) ($latestBackup['size'] ?? '0 Б'),
                    'modified_at' => (string) ($latestBackup['modified_at'] ?? ''),
                    'age_days' => $backupAgeDays,
                ],
            ],
            'tasks' => $tasks,
            'permissions' => [
                'problems' => count($permissionProblems),
                'items' => $permissionProblems,
            ],
            'twig_cache' => $twigCache,
            'logs' => [
                'files' => (int) ($logs['files'] ?? 0),
                'total_size' => (string) ($logs['total_size'] ?? '0 Б'),
                'retention_days' => (int) ($logs['retention_days'] ?? 0),
                'errors_count' => count($errors),
                'errors' => array_map(static fn(array $entry): array => [
                    'timestamp' => (string) ($entry['timestamp'] ?? ''),
                    'timestamp_formatted' => (string) ($entry['timestamp_formatted'] ?? ''),
                    'level_label' => (string) ($entry['level_label'] ?? ''),
                    'message' => (string) ($entry['message'] ?? ''),
                    'file' => (string) ($entry['file'] ?? ''),
                    'line' => is_int($entry['line'] ?? null) ? $entry['line'] : null,
                ], $recentErrors),
            ],
            'clear_cache_url' => '/admin/system/clear-cache',
            'url' => '/admin/system',
        ];
    }

    /**
     * @return array{
     *     has_history: bool,
     *     records_count: int,
     *     latest_at: string|null,
     *     latest_at_iso: string|null,
     *     metrics: list<array<string, mixed>>,
     *     command: string,
     *     empty_hint: string
     * }
     */
    private function systemDynamics(): array
    {
        $history = $this->systemCheckHistoryService->dynamics(10);
        $records = $history['records'];
        $current = $history['current'];
        $latestAt = null;
        $latestAtIso = null;

        if ($current !== null) {
            $latestAtIso = (string) $current['recorded_at'];

            try {
                $latestAt = Carbon::parse($latestAtIso)->format('d.m.Y H:i:s');
            } catch (\Throwable) {
                $latestAt = $latestAtIso;
            }
        }

        $metrics = [
            $this->dynamicMetric(
                'database_size',
                'Размер БД',
                $records,
                'database_size_bytes',
                fn(?int $value): string => $value === null
                    ? 'н/д'
                    : $this->systemStatusService->formatBytes($value),
                fn(int $delta): string => $this->formatSignedBytes($delta),
                true,
                'warning',
            ),
            $this->dynamicMetric(
                'disk_free',
                'Свободно на диске',
                $records,
                'disk_free_bytes',
                fn(?int $value): string => $value === null
                    ? 'н/д'
                    : $this->systemStatusService->formatBytes($value),
                fn(int $delta): string => $this->formatSignedBytes($delta),
                false,
                'warning',
            ),
            $this->dynamicMetric(
                'backup_age',
                'Возраст бэкапа',
                $records,
                'backup_age_days',
                fn(?int $value): string => $value === null ? 'нет' : $value . ' дн.',
                fn(int $delta): string => $this->formatSignedInt($delta) . ' дн.',
                true,
                'warning',
            ),
            $this->dynamicMetric(
                'cron_errors',
                'Ошибки cron',
                $records,
                'cron_errors',
                fn(?int $value): string => $value === null ? 'н/д' : (string) $value,
                fn(int $delta): string => $this->formatSignedInt($delta),
                true,
                'danger',
            ),
        ];

        return [
            'has_history' => $current !== null,
            'records_count' => count($records),
            'latest_at' => $latestAt,
            'latest_at_iso' => $latestAtIso,
            'metrics' => $metrics,
            'command' => 'php bin/system-check.php',
            'empty_hint' => 'История системных проверок пока пуста. Запустите php bin/system-check.php (например, из cron), чтобы увидеть динамику.',
        ];
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param callable(int|null): string $formatValue
     * @param callable(int): string $formatDelta
     * @return array<string, mixed>
     */
    private function dynamicMetric(
        string $key,
        string $label,
        array $records,
        string $field,
        callable $formatValue,
        callable $formatDelta,
        bool $growthIsBad,
        string $badDeltaClass,
    ): array {
        $values = [];

        foreach ($records as $record) {
            $value = $record[$field] ?? null;
            $values[] = is_int($value) ? $value : null;
        }

        $currentValue = $values === [] ? null : $values[count($values) - 1];
        $previousValue = count($values) > 1 ? $values[count($values) - 2] : null;
        $positiveValues = array_values(array_filter($values, static fn(?int $value): bool => $value !== null));
        $max = $positiveValues === [] ? 0 : max($positiveValues);
        $points = [];

        foreach ($values as $index => $value) {
            $percent = 0;

            if ($value !== null && $max > 0) {
                $percent = max(6, min(100, (int) round($value / $max * 100)));
            }

            $points[] = [
                'percent' => $percent,
                'recorded_at' => (string) ($records[$index]['recorded_at'] ?? ''),
                'display' => $formatValue($value),
            ];
        }

        if ($currentValue === null || $previousValue === null) {
            $deltaDisplay = '—';
            $deltaClass = 'secondary';
            $deltaTitle = 'Нет предыдущего снимка для сравнения';
        } else {
            $delta = $currentValue - $previousValue;
            $deltaDisplay = $formatDelta($delta);

            if ($delta === 0) {
                $deltaClass = 'secondary';
                $deltaTitle = 'Без изменений к предыдущему снимку';
            } elseif (($delta > 0) === $growthIsBad) {
                $deltaClass = $badDeltaClass;
                $deltaTitle = $delta > 0
                    ? 'Рост показателя к предыдущему снимку'
                    : 'Снижение показателя к предыдущему снимку';
            } else {
                $deltaClass = 'success';
                $deltaTitle = $delta > 0
                    ? 'Рост показателя к предыдущему снимку'
                    : 'Снижение показателя к предыдущему снимку';
            }
        }

        return [
            'key' => $key,
            'label' => $label,
            'current_display' => $formatValue($currentValue),
            'previous_display' => $previousValue === null ? '—' : $formatValue($previousValue),
            'delta_display' => $deltaDisplay,
            'delta_class' => $deltaClass,
            'delta_title' => $deltaTitle,
            'points' => $points,
        ];
    }

    private function formatSignedBytes(int $delta): string
    {
        if ($delta === 0) {
            return '0 Б';
        }

        return ($delta > 0 ? '+' : '-') . $this->systemStatusService->formatBytes(abs($delta));
    }

    private function formatSignedInt(int $delta): string
    {
        if ($delta === 0) {
            return '0';
        }

        return ($delta > 0 ? '+' : '-') . abs($delta);
    }

    private function notFoundSummary(): array
    {
        $logs = $this->notFoundLogService->all()->all();
        $total = count($logs);

        usort($logs, static function (NotFoundLog $left, NotFoundLog $right): int {
            return [
                (int) $right->hits,
                $right->last_seen_at?->getTimestamp() ?? 0,
            ] <=> [
                (int) $left->hits,
                $left->last_seen_at?->getTimestamp() ?? 0,
            ];
        });

        $top = [];

        foreach (array_slice($logs, 0, 5) as $log) {
            $path = (string) $log->path;
            $top[] = [
                'path' => $path,
                'hits' => (int) $log->hits,
                'last_seen' => $log->last_seen_at?->format('d.m.Y H:i') ?? '',
                'last_seen_iso' => $log->last_seen_at?->format('Y-m-d\TH:i:s') ?? '',
                'create_url' => '/admin/redirects/create?source_path=' . rawurlencode($path),
            ];
        }

        return [
            'total' => $total,
            'top' => $top,
            'url' => '/admin/redirects?tab=404',
        ];
    }

    private function redirectSummary(): array
    {
        $rules = $this->redirectService->all()->all();
        $active = 0;
        $hits = 0;

        foreach ($rules as $rule) {
            if ((bool) $rule->is_active) {
                ++$active;
            }

            $hits += (int) $rule->hits;
        }

        usort($rules, static function (RedirectRule $left, RedirectRule $right): int {
            return [
                (int) $right->hits,
                (string) $left->source_path,
            ] <=> [
                (int) $left->hits,
                (string) $right->source_path,
            ];
        });

        $top = [];

        foreach (array_slice($rules, 0, 3) as $rule) {
            $top[] = [
                'id' => (int) $rule->id,
                'source_path' => (string) $rule->source_path,
                'target_url' => (string) $rule->target_url,
                'status_code' => (int) $rule->status_code,
                'hits' => (int) $rule->hits,
                'active' => (bool) $rule->is_active,
                'edit_url' => '/admin/redirects/' . $rule->id . '/edit',
            ];
        }

        return [
            'total' => count($rules),
            'active' => $active,
            'hits' => $hits,
            'top' => $top,
            'url' => '/admin/redirects',
            'create_url' => '/admin/redirects/create',
        ];
    }

    private function dashboardUrl(array $params): string
    {
        return '/admin' . ($params === [] ? '' : '?' . http_build_query($params));
    }
}
