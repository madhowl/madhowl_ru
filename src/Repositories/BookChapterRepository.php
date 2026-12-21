<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\BookChapter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class BookChapterRepository
{
    public function findById(int $bookId, int $id): ?BookChapter
    {
        return BookChapter::query()
            ->where('book_id', $bookId)
            ->find($id);
    }

    public function findByIdWithTrashed(int $bookId, int $id): ?BookChapter
    {
        return BookChapter::withTrashed()
            ->where('book_id', $bookId)
            ->find($id);
    }

    public function findByIdAny(int $id, bool $withTrashed = false): ?BookChapter
    {
        $query = $withTrashed ? BookChapter::withTrashed() : BookChapter::query();

        return $query->find($id);
    }

    /**
     * @return list<int>
     */
    public function findIdsByBook(int $bookId): array
    {
        return BookChapter::withTrashed()
            ->where('book_id', $bookId)
            ->pluck('id')
            ->map(static fn(mixed $id): int => (int) $id)
            ->all();
    }

    public function findBySlug(int $bookId, string $slug): ?BookChapter
    {
        return BookChapter::query()
            ->where('book_id', $bookId)
            ->where('slug', $slug)
            ->first();
    }

    /**
     * @return Collection<int, BookChapter>
     */
    public function findAllByBook(int $bookId, bool $trashed = false): Collection
    {
        $query = $trashed
            ? BookChapter::onlyTrashed()
            : BookChapter::query();

        return $query
            ->where('book_id', $bookId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function findPrevious(BookChapter $chapter): ?BookChapter
    {
        $query = BookChapter::query()->where('book_id', $chapter->book_id);
        $query->where(static function (Builder $query) use ($chapter): void {
            $query->where('sort_order', '<', $chapter->sort_order)
                ->orWhere(static function (Builder $query) use ($chapter): void {
                    $query->where('sort_order', '=', $chapter->sort_order)
                        ->where('id', '<', $chapter->id);
                });
        });

        return $query
            ->latest('sort_order')
            ->latest('id')
            ->first();
    }

    public function findNext(BookChapter $chapter): ?BookChapter
    {
        $query = BookChapter::query()->where('book_id', $chapter->book_id);
        $query->where(static function (Builder $query) use ($chapter): void {
            $query->where('sort_order', '>', $chapter->sort_order)
                ->orWhere(static function (Builder $query) use ($chapter): void {
                    $query->where('sort_order', '=', $chapter->sort_order)
                        ->where('id', '>', $chapter->id);
                });
        });

        return $query
            ->oldest('sort_order')
            ->oldest('id')
            ->first();
    }

    public function countActiveByBook(int $bookId): int
    {
        return BookChapter::query()
            ->where('book_id', $bookId)
            ->count();
    }

    public function maxSortOrder(int $bookId): int
    {
        $value = BookChapter::withTrashed()
            ->where('book_id', $bookId)
            ->max('sort_order');

        return is_numeric($value) ? (int) $value : 0;
    }

    public function slugExists(int $bookId, string $slug, ?int $ignoreId = null): bool
    {
        $query = BookChapter::query()
            ->where('book_id', $bookId)
            ->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->exists();
    }

    public function save(BookChapter $chapter): void
    {
        $chapter->save();
    }

    public function delete(BookChapter $chapter): void
    {
        $chapter->delete();
    }

    public function restore(BookChapter $chapter): void
    {
        $chapter->restore();
    }

    public function forceDelete(BookChapter $chapter): void
    {
        $chapter->forceDelete();
    }
}
