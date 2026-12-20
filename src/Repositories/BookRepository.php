<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;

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

    public function paginateForAdmin(
        int $page = 1,
        int $perPage = 20,
        string $query = '',
        ?BookType $type = null,
        ?BookStatus $status = null,
        bool $trashed = false,
    ): Page {
        $perPage = max(1, $perPage);
        $baseQuery = $trashed ? Book::onlyTrashed() : Book::query();

        if ($trashed) {
            $baseQuery->withCount(['chapters' => static function (Builder $query): void {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }]);
        } else {
            $baseQuery->withCount('chapters');
        }

        if ($query !== '') {
            $baseQuery->where(static function (Builder $queryBuilder) use ($query): void {
                $like = '%' . $query . '%';
                $queryBuilder->where('title', 'like', $like)
                    ->orWhere('subtitle', 'like', $like)
                    ->orWhere('slug', 'like', $like);
            });
        }

        if ($type !== null) {
            $baseQuery->where('type', $type->value);
        }

        if ($status !== null) {
            $baseQuery->where('status', $status->value);
        }

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->orderByDesc($trashed ? 'deleted_at' : 'created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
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

    public function countAll(): int
    {
        return Book::query()->count();
    }

    public function countPublished(): int
    {
        return Book::published()->count();
    }

    public function countByStatus(BookStatus $status): int
    {
        return Book::query()
            ->where('status', $status->value)
            ->count();
    }

    public function countChapters(): int
    {
        return BookChapter::query()
            ->whereIn('book_id', Book::query()->select('id'))
            ->count();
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
