<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Filters\ArticleListFilter;
use App\Models\Article;
use App\Models\ArticleStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

final class ArticleRepository
{
    public function findById(int $id): ?Article
    {
        return Article::query()->find($id);
    }

    public function findByIdWithRelations(int $id, bool $withTrashed = false): ?Article
    {
        $query = $withTrashed ? Article::withTrashed() : Article::query();

        return $query
            ->with(['author', 'categories', 'tags'])
            ->find($id);
    }

    public function findPublishedBySlug(string $slug): ?Article
    {
        return Article::published()
            ->with(['author', 'categories', 'tags'])
            ->where('slug', $slug)
            ->first();
    }

    public function countPublished(?int $authorId = null): int
    {
        $query = Article::published();

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countAll(?int $authorId = null): int
    {
        $query = Article::query();

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countByStatus(ArticleStatus $status, ?int $authorId = null): int
    {
        $query = Article::query()
            ->where('status', $status->value);

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countStaleDrafts(int $days = 14, ?int $authorId = null): int
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Draft->value)
            ->where('updated_at', '<', Carbon::now()->subDays(max(1, $days)));

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    /**
     * Черновики и архивные статьи с уже прошедшей датой публикации.
     */
    public function countOverdueScheduled(?int $authorId = null): int
    {
        $query = Article::query()
            ->whereIn('status', [ArticleStatus::Draft->value, ArticleStatus::Archived->value])
            ->whereNotNull('published_at')
            ->where('published_at', '<=', Carbon::now());

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countPublishedWithoutCategory(?int $authorId = null): int
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->whereDoesntHave('categories');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countPublishedWithoutCover(?int $authorId = null): int
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->where(static function ($query): void {
                $query->whereNull('cover_path')
                    ->orWhere('cover_path', '');
            });

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countPublishedWithoutExcerpt(?int $authorId = null): int
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->where(static function ($query): void {
                $query->whereNull('excerpt')
                    ->orWhere('excerpt', '');
            });

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countByAuthor(int $authorId): int
    {
        return Article::withTrashed()
            ->where('author_id', $authorId)
            ->count();
    }

    public function countByCoverPath(string $coverPath): int
    {
        return Article::withTrashed()
            ->where('cover_path', $coverPath)
            ->count();
    }

    public function countByMediaPath(string $path, bool $includeCoverPath): int
    {
        if ($path === '') {
            return 0;
        }

        $query = Article::query()->getConnection()->table('articles');

        if ($includeCoverPath) {
            $query->where(static function ($query) use ($path): void {
                $query->where('cover_path', $path)
                    ->orWhereRaw('INSTR(content, ?) > 0', [$path]);
            });
        } else {
            $query->whereRaw('INSTR(content, ?) > 0', [$path]);
        }

        return (int) $query->count();
    }

    /**
     * Считает использование сразу набора файлов: одна выборка на обложки и одна на контент.
     *
     * @param array<int, string> $paths
     * @return array<string, int>
     */
    public function countUsageMap(array $paths, bool $includeCoverPath): array
    {
        $paths = array_values(array_unique(array_filter(
            $paths,
            static fn(string $path): bool => $path !== ''
        )));

        if ($paths === []) {
            return [];
        }

        /** @var array<string, array<int, true>> $seen */
        $seen = array_fill_keys($paths, []);

        if ($includeCoverPath) {
            $rows = Article::withTrashed()->whereIn('cover_path', $paths)->get(['id', 'cover_path']);

            foreach ($rows as $row) {
                $path = (string) $row->cover_path;

                if (isset($seen[$path])) {
                    $seen[$path][(int) $row->id] = true;
                }
            }
        }

        $rows = Article::query()->getConnection()->table('articles')
            ->select('id', 'content')
            ->where(static function ($query) use ($paths): void {
                foreach ($paths as $path) {
                    $query->orWhereRaw('INSTR(content, ?) > 0', [$path]);
                }
            })
            ->cursor();

        foreach ($rows as $row) {
            $content = (string) $row->content;

            foreach ($paths as $path) {
                if (str_contains($content, $path)) {
                    $seen[$path][(int) $row->id] = true;
                }
            }
        }

        return array_map(static fn(array $ids): int => count($ids), $seen);
    }

    public function replaceMediaFile(string $oldPath, string $newPath, bool $includeCoverPath): int
    {
        if ($oldPath === '' || $oldPath === $newPath) {
            return 0;
        }

        return (int) Article::query()->getConnection()->transaction(
            function () use ($oldPath, $newPath, $includeCoverPath): int {
                /** @var array<int, true> $affected */
                $affected = [];

                if ($includeCoverPath) {
                    $articles = Article::withTrashed()->where('cover_path', $oldPath)->get();

                    foreach ($articles as $article) {
                        $article->cover_path = $newPath;
                        $article->save();
                        $affected[(int) $article->id] = true;
                    }
                }

                $pattern = '#' . preg_quote($oldPath, '#') . '(?![A-Za-z0-9._-])#';
                $articles = Article::withTrashed()
                    ->where('content', 'like', '%' . $oldPath . '%')
                    ->get();

                foreach ($articles as $article) {
                    $content = (string) $article->content;
                    $replaced = preg_replace($pattern, $newPath, $content);

                    if ($replaced === null || $replaced === $content) {
                        continue;
                    }

                    $article->content = $replaced;
                    $article->save();
                    $affected[(int) $article->id] = true;
                }

                return count($affected);
            }
        );
    }

    public function rewriteMediaPrefix(string $oldPrefix, string $newPrefix, bool $includeCoverPath): int
    {
        if ($oldPrefix === '' || $oldPrefix === $newPrefix) {
            return 0;
        }

        return (int) Article::query()->getConnection()->transaction(
            function () use ($oldPrefix, $newPrefix, $includeCoverPath): int {
                /** @var array<int, true> $affected */
                $affected = [];

                if ($includeCoverPath) {
                    $articles = Article::withTrashed()
                        ->where('cover_path', 'like', $oldPrefix . '%')
                        ->get();

                    foreach ($articles as $article) {
                        $coverPath = (string) $article->cover_path;

                        if (!str_starts_with($coverPath, $oldPrefix)) {
                            continue;
                        }

                        $article->cover_path = $newPrefix . substr($coverPath, strlen($oldPrefix));
                        $article->save();
                        $affected[(int) $article->id] = true;
                    }
                }

                $articles = Article::withTrashed()
                    ->where('content', 'like', '%' . $oldPrefix . '%')
                    ->get();

                foreach ($articles as $article) {
                    $content = (string) $article->content;

                    if (!str_contains($content, $oldPrefix)) {
                        continue;
                    }

                    $article->content = str_replace($oldPrefix, $newPrefix, $content);
                    $article->save();
                    $affected[(int) $article->id] = true;
                }

                return count($affected);
            }
        );
    }

    /**
     * @return Collection<int, Article>
     */
    public function findLatestPublished(int $limit = 20): Collection
    {
        return Article::published()
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Опубликованные статьи для карты сайта: только поля, нужные для URL и lastmod.
     *
     * @return Collection<int, Article>
     */
    public function findPublishedForSitemap(): Collection
    {
        return Article::published()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get(['id', 'slug', 'published_at', 'updated_at']);
    }

    /**
     * @param array<int, int> $categoryIds
     * @return Collection<int, Article>
     */
    public function findRelatedPublished(int $articleId, array $categoryIds, int $limit = 3): Collection
    {
        $query = Article::published()->with(['author', 'categories']);

        if ($categoryIds !== []) {
            $query->whereHas(
                'categories',
                static fn($query) => $query->whereIn('categories.id', $categoryIds)
            );
        }

        return $query
            ->whereKeyNot($articleId)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Предыдущая в ленте статья — более старая, чем указанная.
     *
     * Статьи без `published_at` считаются самыми старыми и идут после датированных;
     * внутри одной даты порядок определяется по `id`.
     */
    public function findPreviousPublished(Article $article): ?Article
    {
        $query = Article::published();

        if ($article->published_at === null) {
            return $query
                ->where('published_at', null)
                ->where('id', '<', (int) $article->id)
                ->latest('id')
                ->first();
        }

        return $query
            ->where(static function ($query) use ($article): void {
                $query->where('published_at', null)
                    ->orWhere('published_at', '<', $article->published_at)
                    ->orWhere(static function ($query) use ($article): void {
                        $query->where('published_at', '=', $article->published_at)
                            ->where('id', '<', (int) $article->id);
                    });
            })
            ->latest('published_at')
            ->latest('id')
            ->first();
    }

    /**
     * Следующая в ленте статья — более новая, чем указанная.
     */
    public function findNextPublished(Article $article): ?Article
    {
        $query = Article::published();

        if ($article->published_at === null) {
            $next = $query
                ->where('published_at', null)
                ->where('id', '>', (int) $article->id)
                ->oldest('id')
                ->first();

            if ($next !== null) {
                return $next;
            }

            return Article::published()
                ->where('published_at', '!=', null)
                ->oldest('published_at')
                ->oldest('id')
                ->first();
        }

        return $query
            ->where('published_at', '!=', null)
            ->where(static function ($query) use ($article): void {
                $query->where('published_at', '>', $article->published_at)
                    ->orWhere(static function ($query) use ($article): void {
                        $query->where('published_at', '=', $article->published_at)
                            ->where('id', '>', (int) $article->id);
                    });
            })
            ->oldest('published_at')
            ->oldest('id')
            ->first();
    }

    /**
     * @return Collection<int, Article>
     */
    public function findLatestForAdmin(int $limit = 5, ?int $authorId = null): Collection
    {
        $query = Article::query()
            ->with('categories')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @return Collection<int, Article>
     */
    public function findLatestDrafts(int $limit = 3, ?int $authorId = null): Collection
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Draft->value)
            ->orderByDesc('updated_at');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query
            ->limit(max(1, $limit))
            ->get();
    }

    public function findStaleDraft(int $days = 14, ?int $authorId = null): ?Article
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Draft->value)
            ->where('updated_at', '<', Carbon::now()->subDays(max(1, $days)))
            ->oldest('updated_at')
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    public function findOverdueScheduled(?int $authorId = null): ?Article
    {
        $query = Article::query()
            ->where(static function ($query): void {
                $query->where('status', ArticleStatus::Draft->value)
                    ->orWhere('status', ArticleStatus::Archived->value);
            })
            ->where('published_at', '!=', null)
            ->where('published_at', '<=', Carbon::now())
            ->oldest('published_at')
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    public function findPublishedWithoutCategory(?int $authorId = null): ?Article
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->whereDoesntHave('categories')
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    public function findPublishedWithoutCover(?int $authorId = null): ?Article
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->where(static function ($query): void {
                $query->whereNull('cover_path')
                    ->orWhere('cover_path', '');
            })
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    public function findPublishedWithoutExcerpt(?int $authorId = null): ?Article
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->where(static function ($query): void {
                $query->whereNull('excerpt')
                    ->orWhere('excerpt', '');
            })
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    public function paginateForAdmin(ArticleListFilter $filter): Page
    {
        $baseQuery = $filter->trashed ? Article::onlyTrashed() : Article::query();

        if ($filter->query !== '') {
            $baseQuery->where('title', 'like', '%' . $filter->query . '%');
        }

        if ($filter->scheduled) {
            $baseQuery->where('status', ArticleStatus::Published->value)
                ->where('published_at', '>', Carbon::now());
        } elseif ($filter->status === ArticleStatus::Published) {
            $baseQuery->where('status', ArticleStatus::Published->value)
                ->where(static function ($query): void {
                    $query->whereNull('published_at')
                        ->orWhere('published_at', '<=', Carbon::now());
                });
        } elseif ($filter->status !== null) {
            $baseQuery->where('status', $filter->status->value);
        }

        if ($filter->categoryId !== null) {
            $baseQuery->whereHas(
                'categories',
                static fn($query) => $query->where('categories.id', $filter->categoryId),
            );
        }

        if ($filter->tagId !== null) {
            $baseQuery->whereHas(
                'tags',
                static fn($query) => $query->where('tags.id', $filter->tagId),
            );
        }

        if ($filter->authorId !== null) {
            $baseQuery->where('author_id', $filter->authorId);
        }

        if ($filter->dateFrom !== null) {
            $baseQuery->where('published_at', '>=', $filter->dateFrom->copy()->startOfDay());
        }

        if ($filter->dateTo !== null) {
            $baseQuery->where('published_at', '<=', $filter->dateTo->copy()->endOfDay());
        }

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $filter->perPage));
        $page = min(max(1, $filter->page), $lastPage);

        $items = $baseQuery
            ->with('categories')
            ->orderBy($filter->sort, $filter->dir)
            ->orderByDesc('id')
            ->forPage($page, $filter->perPage)
            ->get();

        return new Page($items, $total, $filter->perPage, $page);
    }

    /**
     * Ближайшие запланированные статьи для дашборда.
     *
     * @return Collection<int, Article>
     */
    public function findScheduledForAdmin(int $limit = 5, ?int $authorId = null): Collection
    {
        $query = Article::query()
            ->where('status', ArticleStatus::Published->value)
            ->where('published_at', '>', Carbon::now())
            ->with('categories')
            ->orderBy('published_at')
            ->orderBy('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query
            ->limit(max(1, $limit))
            ->get();
    }

    public function countCreatedBetween(Carbon $from, Carbon $to, ?int $authorId = null): int
    {
        $query = Article::query()
            ->whereBetween('created_at', [$from, $to]);

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    /**
     * @return array<int, array{label: string, count: int}>
     */
    public function publicationCountsByDay(int $days = 14, ?int $authorId = null): array
    {
        $start = Carbon::now()->subDays(max(1, $days) - 1)->startOfDay();
        $counts = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i);
            $counts[$day->format('Y-m-d')] = [
                'label' => $day->format('d.m'),
                'count' => 0,
            ];
        }

        $query = Article::query()
            ->where('created_at', '>=', $start);

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        $dates = $query->pluck('created_at');

        foreach ($dates as $date) {
            $key = Carbon::parse((string) $date)->format('Y-m-d');

            if (isset($counts[$key])) {
                $counts[$key]['count']++;
            }
        }

        return array_values($counts);
    }

    public function publishNow(Article $article): void
    {
        $article->status = ArticleStatus::Published;
        $article->published_at = Carbon::now();
        $article->save();
    }

    public function unpublish(Article $article): void
    {
        $article->status = ArticleStatus::Draft;
        $article->save();
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $query = Article::withTrashed()->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->exists();
    }

    public function paginatePublished(int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);
        $total = $this->countPublished();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = Article::published()
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * @param array<int, int> $categoryIds
     */
    public function paginatePublishedByCategoryIds(array $categoryIds, int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);

        if ($categoryIds === []) {
            return new Page(new Collection(), 0, $perPage, 1);
        }

        $baseQuery = Article::published()
            ->whereHas('categories', fn($query) => $query->whereIn('categories.id', $categoryIds));

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    public function paginatePublishedByTagId(int $tagId, int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);

        $baseQuery = Article::published()
            ->whereHas('tags', fn($query) => $query->where('tags.id', $tagId));

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * Ищет опубликованные статьи по заголовку, описанию и тексту.
     *
     * Символы LIKE (% и _) и обратный слэш вырезаются из запроса,
     * чтобы пользователь не мог подменить шаблон поиска.
     */
    public function paginatePublishedBySearch(string $term, int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);
        $term = $this->normalizeSearchTerm($term);

        if ($term === '') {
            return new Page(new Collection(), 0, $perPage, 1);
        }

        $like = '%' . $term . '%';

        $baseQuery = Article::published()
            ->where(static function ($query) use ($like): void {
                $query->where('title', 'like', $like)
                    ->orWhere('excerpt', 'like', $like)
                    ->orWhere('content', 'like', $like);
            });

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->with(['author', 'categories'])
            ->orderByRaw('CASE WHEN title LIKE ? THEN 0 ELSE 1 END', [$like])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * @param array<int, int>|null $categoryIds
     * @param array<int, int>|null $tagIds
     */
    public function save(Article $article, ?array $categoryIds = null, ?array $tagIds = null): void
    {
        $article->getConnection()->transaction(function () use ($article, $categoryIds, $tagIds): void {
            $article->save();

            if ($categoryIds !== null) {
                $article->categories()->sync($categoryIds);
            }

            if ($tagIds !== null) {
                $article->tags()->sync($tagIds);
            }
        });
    }

    public function delete(Article $article): void
    {
        $article->delete();
    }

    public function restore(Article $article): void
    {
        $article->restore();
    }

    /**
     * Заменяет категории статьи, не изменяя её теги и остальные поля.
     *
     * @param array<int, int> $categoryIds
     */
    public function replaceCategories(Article $article, array $categoryIds): void
    {
        $article->getConnection()->transaction(static function () use ($article, $categoryIds): void {
            $article->categories()->sync($categoryIds);
        });
    }

    public function forceDelete(Article $article): void
    {
        $article->forceDelete();
    }

    private function normalizeSearchTerm(string $term): string
    {
        $term = (string) preg_replace('/[%_\\\\]+/u', ' ', $term);
        $term = (string) preg_replace('/\s+/u', ' ', $term);

        return trim($term);
    }
}
