<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Repositories\CategoryRepository;
use DomainException;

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
     * Собирает полный иерархический путь категории (например, "news/tech/php")
     */
    public function buildPath(Category $category): string
    {
        $ancestors = $this->repository->getAncestors($category);
        $slugs = array_map(static fn (Category $item): string => $item->slug, $ancestors);

        return implode('/', $slugs);
    }

    /**
     * Собирает URL категории с префиксом (например, "/categories/news/tech/php")
     */
    public function buildUrl(Category $category, string $prefix = '/categories'): string
    {
        $path = $this->buildPath($category);

        return rtrim($prefix, '/') . '/' . $path;
    }

    /**
     * Проверяет, что новый parent_id не создает цикл в дереве
     */
    private function assertNoCycle(Category $category): void
    {
        if ($category->parent_id === null) {
            return;
        }

        // 1. Проверка ссылки на саму себя
        if ($category->exists && $category->id === $category->parent_id) {
            throw new DomainException('Категория не может быть родительской для самой себя.');
        }

        // 2. Проверка, что parent_id не является потомком текущей категории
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
