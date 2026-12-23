<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Models\AdminAction;

final class AdminActionRepository
{
    public function save(AdminAction $action): void
    {
        $action->save();
    }

    public function paginate(int $page = 1, int $perPage = 30, ?string $actionFilter = null): Page
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $query = AdminAction::query();

        if ($actionFilter !== null && $actionFilter !== '') {
            $query->where('action', $actionFilter);
        }

        $total = (clone $query)->count();
        $items = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }
}
