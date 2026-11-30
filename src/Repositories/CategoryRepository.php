<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Collection;

final class CategoryRepository
{
    public function findById(int $id): ?Category
    {
        return Category::query()->find($id);
    }

    public function findBySlug(string $slug): ?Category
    {
        return Category::query()->where('slug', $slug)->first();
    }

    /** @return Collection<int, Category> */
    public function findAll(): Collection
    {
        return Category::query()->orderBy('name')->get();
    }

    /** @return Collection<int, Category> */
    public function findByArticleId(int $articleId): Collection
    {
        return Category::query()
            ->whereHas('articles', fn($query) => $query->whereKey($articleId))
            ->orderBy('name')
            ->get();
    }

    public function save(Category $category): void
    {
        $category->save();
    }

    public function delete(Category $category): void
    {
        $category->delete();
    }
}
