<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;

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

    /**
     * Поиск категории по иерархическому пути вида "php/laravel/eloquent"
     */
    public function findByPath(string $path): ?Category
    {
        $slugs = array_values(array_filter(explode('/', trim($path, '/'))));
        if ($slugs === []) {
            return null;
        }

        $all = $this->findAll();
        $parentId = null;
        $found = null;

        foreach ($slugs as $slug) {
            $found = $all->first(
                fn(Category $cat): bool => $cat->parent_id === $parentId && $cat->slug === $slug
            );

            if ($found === null) {
                return null;
            }

            $parentId = $found->id;
        }

        return $found;
    }

    /** @return Collection<int, Category> */
    public function findAll(): Collection
    {
        return Category::query()
            ->withCount(['articles as count' => static function (Builder $query): void {
                $query->where('status', ArticleStatus::Published->value)
                    ->where(static function (Builder $query): void {
                        $query->whereNull('published_at')
                            ->orWhere('published_at', '<=', Carbon::now());
                    });
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Категории для админки с количеством всех связанных статей (включая корзину).
     *
     * @return Collection<int, Category>
     */
    public function findAllWithLinkedArticleCounts(): Collection
    {
        return Category::query()
            ->withCount(['articles as articles_count' => static function (Builder $query): void {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function count(): int
    {
        return Category::query()->count();
    }

    public function countEmpty(): int
    {
        return Category::query()
            ->whereDoesntHave('articles')
            ->count();
    }

    public function countLinkedArticles(Category $category): int
    {
        return Article::withTrashed()
            ->whereHas('categories', static function (Builder $query) use ($category): void {
                $query->where('categories.id', $category->id);
            })
            ->count();
    }

    /**
     * Возвращает корневые категории со всеми потомками и полем count за 1 запрос к БД
     *
     * @return Collection<int, Category>
     */
    public function getTree(): Collection
    {
        return $this->buildTree($this->findAll());
    }

    /**
     * Собирает дерево из уже загруженной коллекции категорий.
     *
     * @param Collection<int, Category> $all
     * @return Collection<int, Category>
     */
    public function buildTree(Collection $all): Collection
    {
        $grouped = $all->groupBy('parent_id');

        foreach ($all as $category) {
            $category->setRelation('children', $grouped->get($category->id, new Collection()));
        }

        return $grouped->get(null, new Collection());
    }

    public function findSubtreeById(int $id): ?Category
    {
        return Category::query()
            ->with('childrenRecursive')
            ->find($id);
    }

    /**
     * Возвращает цепочку предков от корня до текущей категории (для хлебных крошек и URL)
     *
     * @return array<int, Category>
     */
    public function getAncestors(Category $category): array
    {
        $allById = $this->findAll()->keyBy('id');
        $chain = [];
        $current = $category;
        $visited = [];

        while ($current !== null && !isset($visited[$current->id])) {
            $visited[$current->id] = true;
            array_unshift($chain, $current);
            $current = $current->parent_id ? $allById->get($current->parent_id) : null;
        }

        return $chain;
    }

    /** @return Collection<int, Category> */
    public function findByArticleId(int $articleId): Collection
    {
        return Category::query()
            ->whereHas('articles', fn($query) => $query->whereKey($articleId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $query = Category::query()->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->exists();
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
