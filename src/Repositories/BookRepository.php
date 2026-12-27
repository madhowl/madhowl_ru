<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Filters\BookListFilter;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;

final class BookRepository
{
    public function findById(int $id): ?Book
    {
        return Book::query()->find($id);
    }

    public function findByIdWithTrashed(int $id): ?Book
    {
        return Book::withTrashed()->find($id);
    }

    public function findByIdWithChapters(int $id): ?Book
    {
        return Book::query()
            ->with(['author', 'chapters'])
            ->find($id);
    }

    public function findPublishedBySlug(string $slug): ?Book
    {
        return Book::published()
            ->with(['author', 'chapters'])
            ->where('slug', $slug)
            ->first();
    }

    public function paginatePublished(int $page = 1, int $perPage = 9, ?BookType $type = null): Page
    {
        $perPage = max(1, $perPage);
        $baseQuery = Book::published()->with('author')->withCount('chapters');

        if ($type !== null) {
            $baseQuery->where('type', $type->value);
        }

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    public function paginateForAdmin(BookListFilter $filter): Page
    {
        $baseQuery = $filter->trashed ? Book::onlyTrashed() : Book::query();

        if ($filter->trashed) {
            $baseQuery->withCount(['chapters' => static function (Builder $query): void {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }]);
        } else {
            $baseQuery->withCount('chapters');
        }

        if ($filter->query !== '') {
            $baseQuery->where(static function (Builder $queryBuilder) use ($filter): void {
                $like = '%' . $filter->query . '%';
                $queryBuilder->where('title', 'like', $like)
                    ->orWhere('subtitle', 'like', $like)
                    ->orWhere('slug', 'like', $like);
            });
        }

        if ($filter->type !== null) {
            $baseQuery->where('type', $filter->type->value);
        }

        if ($filter->scheduled) {
            $baseQuery->where('status', BookStatus::Published->value)
                ->where('published_at', '>', Carbon::now());
        } elseif ($filter->status === BookStatus::Published) {
            $baseQuery->where('status', BookStatus::Published->value)
                ->where(static function (Builder $query): void {
                    $query->whereNull('published_at')
                        ->orWhere('published_at', '<=', Carbon::now());
                });
        } elseif ($filter->status !== null) {
            $baseQuery->where('status', $filter->status->value);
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
            ->orderBy($filter->sort, $filter->dir)
            ->orderByDesc('id')
            ->forPage($page, $filter->perPage)
            ->get();

        return new Page($items, $total, $filter->perPage, $page);
    }

    /**
     * Ближайшие запланированные книги для дашборда.
     *
     * @return Collection<int, Book>
     */
    public function findScheduledForAdmin(int $limit = 5, ?int $authorId = null): Collection
    {
        $query = Book::query()
            ->where('status', BookStatus::Published->value)
            ->where('published_at', '>', Carbon::now())
            ->orderBy('published_at')
            ->orderBy('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query
            ->limit(max(1, $limit))
            ->get();
    }

    public function findStaleDraft(int $days = 14, ?int $authorId = null): ?Book
    {
        $query = Book::query()
            ->where('status', BookStatus::Draft->value)
            ->where('updated_at', '<', Carbon::now()->subDays(max(1, $days)))
            ->oldest('updated_at')
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    public function findOverdueScheduled(?int $authorId = null): ?Book
    {
        $query = Book::query()
            ->where(static function ($query): void {
                $query->where('status', BookStatus::Draft->value)
                    ->orWhere('status', BookStatus::Archived->value);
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

    public function findPublishedWithoutChapters(?int $authorId = null): ?Book
    {
        $query = Book::query()
            ->where('status', BookStatus::Published->value)
            ->whereDoesntHave('chapters')
            ->oldest('id');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->first();
    }

    /**
     * @return Collection<int, Book>
     */
    public function findPublishedForSitemap(): Collection
    {
        return Book::published()
            ->with(['chapters' => static function ($query): void {
                $query->select(['id', 'book_id', 'slug', 'updated_at']);
            }])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get(['id', 'slug', 'published_at', 'updated_at']);
    }

    /**
     * @return Collection<int, Book>
     */
    public function findPublishedForFeed(int $limit = 20): Collection
    {
        return Book::published()
            ->with('author')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @return Collection<int, BookChapter>
     */
    public function findLatestChaptersForFeed(int $limit = 20): Collection
    {
        $query = BookChapter::query();
        $query->whereIn('book_id', Book::published()->select('id'));

        return $query
            ->with(['book.author'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    public function countByAuthor(int $authorId): int
    {
        return Book::withTrashed()
            ->where('author_id', $authorId)
            ->count();
    }

    public function countAll(?int $authorId = null): int
    {
        $query = Book::query();

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countPublished(?int $authorId = null): int
    {
        $query = Book::published();

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countByStatus(BookStatus $status, ?int $authorId = null): int
    {
        $query = Book::query()
            ->where('status', $status->value);

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countChapters(?int $authorId = null): int
    {
        $query = BookChapter::query();

        if ($authorId !== null) {
            $query->whereIn(
                'book_id',
                Book::query()->where('author_id', $authorId)->select('id')
            );
        } else {
            $query->whereIn('book_id', Book::query()->select('id'));
        }

        return $query->count();
    }

    public function countStaleDrafts(int $days = 14, ?int $authorId = null): int
    {
        $query = Book::query()
            ->where('status', BookStatus::Draft->value)
            ->where('updated_at', '<', Carbon::now()->subDays(max(1, $days)));

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    /**
     * Черновики и архивные книги с уже прошедшей датой публикации.
     */
    public function countOverdueScheduled(?int $authorId = null): int
    {
        $query = Book::query()
            ->whereIn('status', [BookStatus::Draft->value, BookStatus::Archived->value])
            ->whereNotNull('published_at')
            ->where('published_at', '<=', Carbon::now());

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countPublishedWithoutChapters(?int $authorId = null): int
    {
        $query = Book::query()
            ->where('status', BookStatus::Published->value)
            ->whereDoesntHave('chapters');

        if ($authorId !== null) {
            $query->where('author_id', $authorId);
        }

        return $query->count();
    }

    public function countByCoverPath(string $coverPath): int
    {
        return Book::withTrashed()
            ->where('cover_path', $coverPath)
            ->count();
    }

    public function countByMediaPath(string $path, bool $includeCoverPath): int
    {
        if ($path === '') {
            return 0;
        }

        $count = 0;

        if ($includeCoverPath) {
            $count += Book::withTrashed()->where('cover_path', $path)->count();
        }

        $count += BookChapter::withTrashed()
            ->whereRaw('INSTR(content, ?) > 0', [$path])
            ->count();

        return $count;
    }

    /**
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

        /** @var array<string, array<string, true>> $seen */
        $seen = array_fill_keys($paths, []);

        if ($includeCoverPath) {
            $books = Book::withTrashed()
                ->whereIn('cover_path', $paths)
                ->get(['id', 'cover_path']);

            foreach ($books as $book) {
                $path = (string) $book->cover_path;

                if (isset($seen[$path])) {
                    $seen[$path]['b' . $book->id] = true;
                }
            }
        }

        $rows = BookChapter::withTrashed()
            ->select('id', 'content')
            ->where(static function (Builder $query) use ($paths): void {
                foreach ($paths as $path) {
                    $query->orWhereRaw('INSTR(content, ?) > 0', [$path]);
                }
            })
            ->cursor();

        foreach ($rows as $row) {
            $content = (string) $row->content;

            foreach ($paths as $path) {
                if (str_contains($content, $path)) {
                    $seen[$path]['c' . $row->id] = true;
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

        return (int) Book::withTrashed()->getConnection()->transaction(
            function () use ($oldPath, $newPath, $includeCoverPath): int {
                /** @var array<string, true> $affected */
                $affected = [];

                if ($includeCoverPath) {
                    $books = Book::withTrashed()->where('cover_path', $oldPath)->get();

                    foreach ($books as $book) {
                        $book->cover_path = $newPath;
                        $book->save();
                        $affected['b' . $book->id] = true;
                    }
                }

                $pattern = '#' . preg_quote($oldPath, '#') . '(?![A-Za-z0-9._-])#';
                $chapters = BookChapter::withTrashed()
                    ->where('content', 'like', '%' . $oldPath . '%')
                    ->get();

                foreach ($chapters as $chapter) {
                    $content = (string) $chapter->content;
                    $replaced = preg_replace($pattern, $newPath, $content);

                    if ($replaced === null || $replaced === $content) {
                        continue;
                    }

                    $chapter->content = $replaced;
                    $chapter->save();
                    $affected['c' . $chapter->id] = true;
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

        return (int) Book::withTrashed()->getConnection()->transaction(
            function () use ($oldPrefix, $newPrefix, $includeCoverPath): int {
                /** @var array<string, true> $affected */
                $affected = [];

                if ($includeCoverPath) {
                    $books = Book::withTrashed()
                        ->where('cover_path', 'like', $oldPrefix . '%')
                        ->get();

                    foreach ($books as $book) {
                        $coverPath = (string) $book->cover_path;

                        if (!str_starts_with($coverPath, $oldPrefix)) {
                            continue;
                        }

                        $book->cover_path = $newPrefix . substr($coverPath, strlen($oldPrefix));
                        $book->save();
                        $affected['b' . $book->id] = true;
                    }
                }

                $chapters = BookChapter::withTrashed()
                    ->where('content', 'like', '%' . $oldPrefix . '%')
                    ->get();

                foreach ($chapters as $chapter) {
                    $content = (string) $chapter->content;

                    if (!str_contains($content, $oldPrefix)) {
                        continue;
                    }

                    $chapter->content = str_replace($oldPrefix, $newPrefix, $content);
                    $chapter->save();
                    $affected['c' . $chapter->id] = true;
                }

                return count($affected);
            }
        );
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $query = Book::query()->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->exists();
    }

    public function save(Book $book): void
    {
        $book->save();
    }

    public function delete(Book $book): void
    {
        Book::query()->getConnection()->transaction(static function () use ($book): void {
            $book->delete();

            BookChapter::query()
                ->where('book_id', $book->id)
                ->get()
                ->each(static fn(BookChapter $chapter): bool => (bool) $chapter->delete());
        });
    }

    public function restore(Book $book): void
    {
        Book::withTrashed()->getConnection()->transaction(static function () use ($book): void {
            $book->restore();

            BookChapter::onlyTrashed()
                ->where('book_id', $book->id)
                ->get()
                ->each(static fn(BookChapter $chapter): bool => (bool) $chapter->restore());
        });
    }

    public function forceDelete(Book $book): void
    {
        Book::withTrashed()->getConnection()->transaction(static function () use ($book): void {
            BookChapter::withTrashed()
                ->where('book_id', $book->id)
                ->forceDelete();

            $book->forceDelete();
        });
    }
}
