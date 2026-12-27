<?php

declare(strict_types=1);

namespace App\Core\Pagination;

use Illuminate\Support\Collection;

final class Page
{
    public readonly Collection $items;
    public readonly int $total;
    public readonly int $perPage;
    public readonly int $currentPage;

    public function __construct(Collection $items, int $total, int $perPage, int $currentPage)
    {
        $total = max(0, $total);
        $perPage = max(1, $perPage);
        $lastPage = max(1, (int) ceil($total / $perPage));

        $this->items = $items;
        $this->total = $total;
        $this->perPage = $perPage;
        $this->currentPage = min(max(1, $currentPage), $lastPage);
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function offset(): int
    {
        return ($this->currentPage - 1) * $this->perPage;
    }

    public function from(): int
    {
        return $this->items->isEmpty() ? 0 : $this->offset() + 1;
    }

    public function to(): int
    {
        return $this->items->isEmpty() ? 0 : min($this->offset() + $this->items->count(), $this->total);
    }

    public function hasPrevious(): bool
    {
        return $this->currentPage > 1;
    }

    public function hasNext(): bool
    {
        return $this->currentPage < $this->lastPage();
    }

    public function isEmpty(): bool
    {
        return $this->items->isEmpty();
    }
}
