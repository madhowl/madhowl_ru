<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\Category;
use App\Repositories\CategoryRepository;
use DomainException;
use Illuminate\Database\Eloquent\Collection;

final class CategoryService
{
    /** @var Collection<int, Category>|null */
    private ?Collection $allCategories = null;

    public function __construct(
        private readonly CategoryRepository $repository,
    ) {}

    /**
     * Сохраняет категорию с проверкой на отсутствие циклических ссылок
     *
     * @throws DomainException
     */
    public function save(Category $category): void
    {
        $this->assertNoCycle($category);
        $this->repository->save($category);
        $this->allCategories = null;
    }

    public function getById(int $id): ?Category
    {
        return $this->repository->findById($id);
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        return $this->repository->slugExists($slug, $ignoreId);
    }

    public function delete(Category $category): void
    {
        $this->repository->delete($category);
        $this->allCategories = null;
    }

    /**
     * Собирает полный иерархический путь категории (например, "php/laravel/eloquent")
     */
    public function buildPath(Category $category): string
    {
        $ancestors = $this->getAncestors($category);
        $slugs = array_map(static fn(Category $item): string => $item->slug, $ancestors);

        return implode('/', $slugs);
    }

    /**
     * Собирает URL категории с префиксом (например, "/categories/php/laravel/eloquent")
     */
    public function buildUrl(Category $category, string $prefix = '/categories'): string
    {
        $path = $this->buildPath($category);

        return rtrim($prefix, '/') . '/' . $path;
    }

    /**
     * Возвращает цепочку предков от корня до текущей категории.
     *
     * @return array<int, Category>
     */
    public function getAncestors(Category $category): array
    {
        $allById = $this->allCategories()->keyBy('id');
        $chain = [];
        $visited = [];
        $current = $category;

        while ($current !== null && !isset($visited[$current->id])) {
            $visited[$current->id] = true;
            array_unshift($chain, $current);
            $current = $current->parent_id ? $allById->get($current->parent_id) : null;
        }

        return $chain;
    }

    /**
     * Возвращает дерево категорий с заполненным атрибутом url для каждого узла
     *
     * @return Collection<int, Category>
     */
    public function getTreeWithUrls(): Collection
    {
        $all = $this->allCategories();
        $tree = $this->repository->buildTree($all);
        $this->attachUrls($tree);

        return $tree;
    }

    /**
     * Возвращает плоский список категорий с URL в порядке обхода дерева.
     *
     * @return array<int, Category>
     */
    public function getFlatTreeWithUrls(): array
    {
        $flat = [];
        $this->flattenTree($this->getTreeWithUrls(), $flat);

        return $flat;
    }

    public function countAll(): int
    {
        return $this->allCategories()->count();
    }

    public function countLinkedArticles(Category $category): int
    {
        return $this->repository->countLinkedArticles($category);
    }

    /**
     * Возвращает плоский список категорий с глубиной и количеством всех связанных статей.
     *
     * @return array<int, array{
     *     id: int,
     *     name: string,
     *     slug: string,
     *     sort_order: int,
     *     depth: int,
     *     articles_count: int
     * }>
     */
    public function getFlatOptionsWithArticleCounts(): array
    {
        $tree = $this->repository->buildTree($this->repository->findAllWithLinkedArticleCounts());
        $options = [];

        $walk = static function (iterable $categories, int $depth) use (&$walk, &$options): void {
            foreach ($categories as $category) {
                $options[] = [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                    'slug' => (string) $category->slug,
                    'sort_order' => (int) $category->sort_order,
                    'depth' => $depth,
                    'articles_count' => (int) ($category->articles_count ?? 0),
                ];

                if ($category->relationLoaded('children')) {
                    $walk($category->children, $depth + 1);
                }
            }
        };

        $walk($tree, 0);

        return $options;
    }

    /**
     * Возвращает плоский список категорий для select-полей админки.
     *
     * @return array<int, array{id: int, name: string, slug: string, sort_order: int, depth: int}>
     */
    public function getFlatOptions(?int $excludeId = null): array
    {
        $options = [];

        $walk = static function (iterable $categories, int $depth) use (&$walk, &$options, $excludeId): void {
            foreach ($categories as $category) {
                if ($excludeId !== null && (int) $category->id === $excludeId) {
                    continue;
                }

                $options[] = [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                    'slug' => (string) $category->slug,
                    'sort_order' => (int) $category->sort_order,
                    'depth' => $depth,
                ];

                if ($category->relationLoaded('children')) {
                    $walk($category->children, $depth + 1);
                }
            }
        };

        $walk($this->getTreeWithUrls(), 0);

        return $options;
    }

    /**
     * Возвращает массив ID самой категории и всех её потомков
     *
     * @return array<int, int>
     */
    public function getDescendantIdsWithSelf(Category $category): array
    {
        $all = $this->allCategories();
        $childrenByParent = $all->groupBy(static fn(Category $item): int|string => $item->parent_id ?? '');

        $ids = [];
        $visited = [];
        $queue = [(int) $category->id];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $ids[] = $id;

            /** @var Category $child */
            foreach ($childrenByParent->get($id, new Collection()) as $child) {
                $queue[] = (int) $child->id;
            }
        }

        return $ids;
    }

    /**
     * @param iterable<int, Category> $categories
     * @param array<int, Category> $flat
     */
    private function flattenTree(iterable $categories, array &$flat): void
    {
        foreach ($categories as $category) {
            $flat[] = $category;

            if ($category->relationLoaded('children')) {
                $this->flattenTree($category->children, $flat);
            }
        }
    }

    /**
     * Прикрепляет к каждой статье атрибут category (name, url, class) для карточки поста
     *
     * @param iterable<int, Article> $articles
     */
    public function attachCategoryDataToArticles(iterable $articles): void
    {
        $allById = $this->allCategories()->keyBy('id');

        foreach ($articles as $article) {
            $primaryCategory = $article->categories->first();

            if ($primaryCategory === null) {
                $article->setAttribute('category', null);
                continue;
            }

            $slugs = [];
            $current = $primaryCategory;
            $visited = [];

            while ($current !== null && !isset($visited[$current->id])) {
                $visited[$current->id] = true;
                array_unshift($slugs, $current->slug);
                $current = $current->parent_id ? $allById->get($current->parent_id) : null;
            }

            $rootSlug = $slugs[0] ?? 'default';

            $article->setAttribute('category', [
                'name' => $primaryCategory->name,
                'url' => '/categories/' . implode('/', $slugs),
                'class' => 'badge-' . $rootSlug,
            ]);
        }
    }

    /** @return Collection<int, Category> */
    private function allCategories(): Collection
    {
        if ($this->allCategories === null) {
            $this->allCategories = $this->repository->findAll();
        }

        return $this->allCategories;
    }

    /**
     * @param iterable<int, Category> $categories
     */
    private function attachUrls(iterable $categories, string $parentPath = ''): void
    {
        foreach ($categories as $category) {
            $path = $parentPath === '' ? $category->slug : $parentPath . '/' . $category->slug;
            $category->setAttribute('url', '/categories/' . $path);

            if ($category->relationLoaded('children')) {
                $this->attachUrls($category->children, $path);
            }
        }
    }

    /**
     * Проверяет, что новый parent_id не создает цикл в дереве
     */
    private function assertNoCycle(Category $category): void
    {
        if ($category->parent_id === null) {
            return;
        }

        if ($category->exists && $category->id === $category->parent_id) {
            throw new DomainException('Категория не может быть родительской для самой себя.');
        }

        $allById = $this->allCategories()->keyBy('id');

        if (!$allById->has($category->parent_id)) {
            throw new DomainException('Указанная родительская категория не существует.');
        }

        $currentId = $category->parent_id;
        $visited = [];

        while ($currentId !== null) {
            if (isset($visited[$currentId])) {
                throw new DomainException('В дереве категорий обнаружен цикл.');
            }

            if ($category->exists && $currentId === $category->id) {
                throw new DomainException('Нельзя выбрать дочернюю категорию в качестве родительской.');
            }

            $visited[$currentId] = true;
            $parent = $allById->get($currentId);
            $currentId = $parent?->parent_id;
        }
    }
}
