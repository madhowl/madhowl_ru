<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\ContentView;
use App\Models\ViewTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class ViewRepository
{
    public function increment(ViewTarget $target, int $targetId, Carbon $date): void
    {
        $day = $date->toDateString();
        $now = Carbon::now();

        ContentView::query()->insertOrIgnore([
            'viewable_type' => $target->value,
            'viewable_id' => $targetId,
            'viewed_on' => $day,
            'view_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        ContentView::query()
            ->where('viewable_type', $target->value)
            ->where('viewable_id', $targetId)
            ->where('viewed_on', $day)
            ->increment('view_count');
    }

    public function total(?Carbon $from = null, ?Carbon $to = null, ?int $authorId = null): int
    {
        $query = $this->scopedQuery($authorId);

        if ($from !== null) {
            $query->where('viewed_on', '>=', $from->toDateString());
        }

        if ($to !== null) {
            $query->where('viewed_on', '<=', $to->toDateString());
        }

        return (int) $query->sum('view_count');
    }

    /**
     * @return array<string, int>
     */
    public function totalsByTarget(?Carbon $from = null, ?Carbon $to = null, ?int $authorId = null): array
    {
        $query = $this->scopedQuery($authorId);

        if ($from !== null) {
            $query->where('viewed_on', '>=', $from->toDateString());
        }

        if ($to !== null) {
            $query->where('viewed_on', '<=', $to->toDateString());
        }

        $rows = $query
            ->select('viewable_type')
            ->selectRaw('SUM(view_count) as total')
            ->groupBy('viewable_type')
            ->get();

        $totals = [];

        foreach (ViewTarget::cases() as $target) {
            $totals[$target->value] = 0;
        }

        foreach ($rows as $row) {
            $target = $row->viewable_type;

            if (!$target instanceof ViewTarget) {
                continue;
            }

            $totals[$target->value] = (int) ($row->total ?? 0);
        }

        return $totals;
    }

    /**
     * @return array<string, int>
     */
    public function dailyTotals(Carbon $from, Carbon $to, ?int $authorId = null): array
    {
        $rows = $this->scopedQuery($authorId)
            ->whereBetween('viewed_on', [$from->toDateString(), $to->toDateString()])
            ->select('viewed_on')
            ->selectRaw('SUM(view_count) as total')
            ->groupBy('viewed_on')
            ->orderBy('viewed_on')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $day = Carbon::parse((string) $row->viewed_on)->toDateString();
            $totals[$day] = (int) ($row->total ?? 0);
        }

        return $totals;
    }

    /**
     * @return list<array{target: ViewTarget, id: int, views: int}>
     */
    public function topTargets(
        Carbon $from,
        Carbon $to,
        int $limit = 10,
        ?int $authorId = null,
        ?ViewTarget $target = null,
    ): array {
        $query = $this->scopedQuery($authorId)
            ->whereBetween('viewed_on', [$from->toDateString(), $to->toDateString()]);

        if ($target !== null) {
            $query->where('viewable_type', $target->value);
        }

        $rows = $query
            ->select('viewable_type', 'viewable_id')
            ->selectRaw('SUM(view_count) as total')
            ->groupBy('viewable_type', 'viewable_id')
            ->orderByDesc('total')
            ->orderBy('viewable_type')
            ->orderBy('viewable_id')
            ->limit($limit)
            ->get();

        $targets = [];

        foreach ($rows as $row) {
            $target = $row->viewable_type;

            $targets[] = [
                'target' => $target,
                'id' => (int) $row->viewable_id,
                'views' => (int) ($row->total ?? 0),
            ];
        }

        return $targets;
    }

    /**
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function totalsFor(ViewTarget $target, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        $rows = ContentView::query()
            ->where('viewable_type', $target->value)
            ->whereIn('viewable_id', $ids)
            ->select('viewable_id')
            ->selectRaw('SUM(view_count) as total')
            ->groupBy('viewable_id')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $totals[(int) $row->viewable_id] = (int) ($row->total ?? 0);
        }

        return $totals;
    }

    public function deleteFor(ViewTarget $target, int $targetId): void
    {
        ContentView::query()
            ->where('viewable_type', $target->value)
            ->where('viewable_id', $targetId)
            ->delete();
    }

    public function deleteForBook(int $bookId): void
    {
        $chapterIds = BookChapter::withTrashed()
            ->where('book_id', $bookId)
            ->pluck('id')
            ->map(static fn(mixed $id): int => (int) $id)
            ->all();

        $this->deleteFor(ViewTarget::Book, $bookId);

        if ($chapterIds === []) {
            return;
        }

        ContentView::query()
            ->where('viewable_type', ViewTarget::Chapter->value)
            ->whereIn('viewable_id', $chapterIds)
            ->delete();
    }

    /**
     * Ограничивает выборку просмотров материалами указанного автора
     * (статьи, книги и главы книг этого автора).
     */
    private function scopedQuery(?int $authorId): Builder
    {
        $query = ContentView::query();

        if ($authorId === null) {
            return $query;
        }

        $articleIds = Article::withTrashed()
            ->where('author_id', $authorId)
            ->select('id');
        $bookIds = Book::withTrashed()
            ->where('author_id', $authorId)
            ->select('id');
        $chapterIds = BookChapter::withTrashed()
            ->whereIn('book_id', Book::withTrashed()->where('author_id', $authorId)->select('id'))
            ->select('id');

        return $query->where(static function (Builder $nested) use ($articleIds, $bookIds, $chapterIds): void {
            $nested->where(static function (Builder $articleQuery) use ($articleIds): void {
                $articleQuery->where('viewable_type', ViewTarget::Article->value)
                    ->whereIn('viewable_id', $articleIds);
            })->orWhere(static function (Builder $bookQuery) use ($bookIds): void {
                $bookQuery->where('viewable_type', ViewTarget::Book->value)
                    ->whereIn('viewable_id', $bookIds);
            })->orWhere(static function (Builder $chapterQuery) use ($chapterIds): void {
                $chapterQuery->where('viewable_type', ViewTarget::Chapter->value)
                    ->whereIn('viewable_id', $chapterIds);
            });
        });
    }
}
