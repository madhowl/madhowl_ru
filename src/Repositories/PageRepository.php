<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Page;
use Illuminate\Database\Eloquent\Collection;

final class PageRepository
{
    public function findById(int $id): ?Page
    {
        return Page::query()->find($id);
    }

    public function findByIdWithTrashed(int $id): ?Page
    {
        return Page::withTrashed()->find($id);
    }

    public function findBySlug(string $slug): ?Page
    {
        return Page::query()->where('slug', $slug)->first();
    }

    /** @return Collection<int, Page> */
    public function findAll(): Collection
    {
        return Page::query()
            ->orderBy('sort_order')
            ->orderBy('title')
            ->get();
    }

    /** @return Collection<int, Page> */
    public function findAllInTrash(): Collection
    {
        return Page::onlyTrashed()
            ->orderByDesc('deleted_at')
            ->orderByDesc('id')
            ->get();
    }

    /** @return Collection<int, Page> */
    public function findForFooter(): Collection
    {
        return Page::query()
            ->where('show_in_footer', true)
            ->orderBy('sort_order')
            ->orderBy('title')
            ->get();
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $query = Page::withTrashed()->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->exists();
    }

    public function save(Page $page): void
    {
        $page->save();
    }

    public function delete(Page $page): void
    {
        $page->delete();
    }

    public function restore(Page $page): void
    {
        $page->restore();
    }

    public function forceDelete(Page $page): void
    {
        $page->forceDelete();
    }
}
