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

    /**
     * Возвращает корневые категории с заполненным рекурсивным отношением children (за 1 запрос к БД)
     *
     * @return Collection<int, Category>
     */
    public function getTree(): Collection
    {
        $all = $this->findAll();
        $grouped = $all->groupBy('parent_id');

        foreach ($all as $category) {
            $category->setRelation('children', $grouped->get($category->id, new Collection()));
        }

        return $grouped->get(null, new Collection());
    }

    /**
     * Возвращает поддерево конкретной категории
     */
    public function findSubtreeById(int $id): ?Category
    {
        return Category::query()
            ->with('childrenRecursive')
            ->find($id);
    }

    /**
     * Возвращает цепочку предков от корня до текущей категории (для хлебных крошек)
     *
     * @return array<int, Category>
     */
    public function getAncestors(Category $category): array
    {
        $allById = $this->findAll()->keyBy('id');
        $breadcrumbs = [];
        $current = $category;

        while ($current !== null) {
            array_unshift($breadcrumbs, $current);
            $current = $current->parent_id ? $allById->get($current->parent_id) : null;
        }

        return $breadcrumbs;
    }

    /** @return Collection<int, Category> */
    public function findByArticleId(int $articleId): Collection
    {
        return Category::query()
            ->whereHas('articles', fn ($query) => $query->whereKey($articleId))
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
