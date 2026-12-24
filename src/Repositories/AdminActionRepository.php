<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Filters\AuditLogFilter;
use App\Models\AdminAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

final class AdminActionRepository
{
    public function save(AdminAction $action): void
    {
        $action->save();
    }

    public function paginate(
        int $page = 1,
        int $perPage = 30,
        ?string $actionFilter = null,
        ?AuditLogFilter $filter = null,
    ): Page {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $query = $this->filteredQuery($actionFilter, $filter);

        $total = (clone $query)->count();
        $items = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * @return Collection<int, AdminAction>
     */
    public function findForExport(?AuditLogFilter $filter = null, int $limit = 10000): Collection
    {
        return $this->filteredQuery(null, $filter)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min(10000, $limit)))
            ->get();
    }

    /**
     * @return Collection<int, AdminAction>
     */
    public function findRecent(int $limit = 8, ?int $userId = null): Collection
    {
        $query = AdminAction::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query
            ->limit(max(1, min(50, $limit)))
            ->get();
    }

    public function countOlderThan(Carbon $cutoff): int
    {
        return AdminAction::query()
            ->where('created_at', '<', $cutoff)
            ->count();
    }

    public function deleteOlderThan(Carbon $cutoff): int
    {
        return AdminAction::query()
            ->where('created_at', '<', $cutoff)
            ->delete();
    }

    private function filteredQuery(?string $actionFilter, ?AuditLogFilter $filter): Builder
    {
        $query = AdminAction::query();

        if ($filter !== null) {
            if ($filter->action !== null) {
                $query->where('action', $filter->action);
            }

            if ($filter->user !== '') {
                $pattern = $this->likePattern($filter->user);
                $query->where(static function (Builder $nested) use ($pattern): void {
                    $nested->whereRaw("user_name LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("user_email LIKE ? ESCAPE '!'", [$pattern]);
                });
            }

            if ($filter->entityType !== null) {
                $query->where('entity_type', $filter->entityType);
            }

            if ($filter->dateFrom !== null) {
                $query->where('created_at', '>=', $filter->dateFrom->copy()->startOfDay());
            }

            if ($filter->dateTo !== null) {
                $query->where('created_at', '<=', $filter->dateTo->copy()->endOfDay());
            }

            return $query;
        }

        if ($actionFilter !== null && $actionFilter !== '') {
            $query->where('action', $actionFilter);
        }

        return $query;
    }

    private function likePattern(string $term): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

        return '%' . $escaped . '%';
    }
}
