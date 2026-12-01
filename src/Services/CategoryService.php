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
    public function __construct(
        private readonly CategoryRepository $repository
    ) {
    }

    /**
     * Сохраняет категорию с проверкой на отсутствие циклических ссылок
     *
     * @throws DomainException
     */
    public function save(Category $category): void
    {
        $this->assertNoCycle($category);
        $this->repository->save($category);
    }

    /**
     * Собирает полный иерархический путь категории (например, "php/laravel/eloquent")
     */
    public function buildPath(Category $category): string
    {
        $ancestors = $this->repository->getAncestors($category);
        $slugs = array_map(static fn (Category $item): string => $item->slug, $ancestors);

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
     * Возвращает дерево категорий с заполненным атрибутом url для каждого узла
     *
     * @return Collection<int, Category>
     */
    public function getTreeWithUrls(): Collection
    {
        $tree = $this->repository->getTree();
        $this->attachUrls($tree);

        return $tree;
    }

    /**
     * Возвращает массив ID самой категории и всех её потомков
     *
     * @return array<int, int>
     */
    public function getDescendantIdsWithSelf(Category $category): array
    {
        $subtree = $this->repository->findSubtreeById($category->id);
        if ($subtree === null) {
            return [$category->id];
        }

        $ids = [];
        $collect = static function (Category $node) use (&$ids, &$collect): void {
            $ids[] = $node->id;
            foreach ($node->childrenRecursive as $child) {
                $collect($child);
            }
        };

        $collect($subtree);

        return $ids;
    }

    /**
     * Прикрепляет к каждой статье атрибут category (name, url, class) для карточки поста за 1 запрос к БД
     *
     * @param iterable<int, Article> $articles
     */
    public function attachCategoryDataToArticles(iterable $articles): void
    {
        $allById = $this->repository->findAll()->keyBy('id');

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

    /**
     * @param iterable<int, Category> $categories
     */
    private function attachUrls(iterable $categories): void
    {
        foreach ($categories as $category) {
            $category->setAttribute('url', $this->buildUrl($category));
            if ($category->relationLoaded('children')) {
                $this->attachUrls($category->children);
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

        $allById = $this->repository->findAll()->keyBy('id');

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
