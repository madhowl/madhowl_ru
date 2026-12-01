<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Models\Category;
use App\Repositories\ArticleRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Views\FrontView;
use Laminas\Diactoros\Response;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CategoryController
{
    public function __construct(
        private readonly CategoryRepository $categoryRepository,
        private readonly CategoryService $categoryService,
        private readonly ArticleRepository $articleRepository,
        private readonly TagRepository $tagRepository,
        private readonly PaginationPresenter $paginationPresenter,
        private readonly FrontView $frontView,
    ) {
    }

    public function responseWrapper(string $str, int $status = 200): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write($str);

        return $response->withStatus($status);
    }

    /**
     * @param array{path?: string} $args
     * @throws NotFoundException
     */
    public function show(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $rawPath = trim($args['path'] ?? '', '/');
        if ($rawPath === '') {
            throw new NotFoundException('Категория не указана.');
        }

        $category = $this->categoryRepository->findByPath($rawPath);
        if ($category === null) {
            throw new NotFoundException('Категория не найдена.');
        }

        // Формируем хлебные крошки в формате partials/breadcrumbs.html.twig
        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог', 'url' => '/blog'],
        ];

        $ancestors = $this->categoryRepository->getAncestors($category);
        foreach ($ancestors as $ancestor) {
            if ($ancestor->id === $category->id) {
                $breadcrumbs[] = ['label' => 'Категория: ' . $ancestor->name];
            } else {
                $breadcrumbs[] = [
                    'label' => $ancestor->name,
                    'url' => $this->categoryService->buildUrl($ancestor),
                ];
            }
        }

        // Подкатегории текущего уровня с готовыми иерархическими URL
        $children = $category->children->map(fn (Category $child): array => [
            'id' => $child->id,
            'name' => $child->name,
            'url' => $this->categoryService->buildUrl($child),
        ])->all();

        // Дерево категорий с URL для сайдбара
        $sidebarCategories = $this->attachUrlsToTree($this->categoryRepository->getTree());

        // Пагинация статей текущей категории и всех её потомков
        $queryParams = $request->getQueryParams();
        $page = max(1, (int) ($queryParams['page'] ?? 1));

        $categoryIds = $this->categoryService->getDescendantIdsWithSelf($category);
        $articlesPage = $this->articleRepository->paginatePublishedByCategoryIds($categoryIds, $page, 10);

        $currentUrl = $this->categoryService->buildUrl($category);
        $pagination = $this->paginationPresenter->present(
            page: $articlesPage,
            path: $currentUrl,
            query: array_diff_key($queryParams, ['page' => true]),
        );

        $html = $this->frontView->categoryPage([
            'category' => $category,
            'children' => $children,
            'breadcrumbs' => $breadcrumbs,
            'posts' => $articlesPage->items,
            'pagination' => $pagination,
            'sidebar_categories' => $sidebarCategories,
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }

    /**
     * Рекурсивно проставляет атрибут url каждой категории в дереве для сайдбара
     *
     * @param iterable<int, Category> $categories
     * @return iterable<int, Category>
     */
    //    private function attachUrlsToTree(iterable $categories): iterable
    //    {
    //        foreach ($categories as $cat) {
    //            $cat->setAttribute('url', $this->categoryService->buildUrl($cat));
    //            if ($cat->relationLoaded('children')) {
    //                $this->attachUrlsToTree($cat->children);
    //            }
    //        }
    //
    //        return $categories;
    //    }

    /**
     * Рекурсивно проставляет url и суммарный count по поддереву для сайдбара
     *
     * @param iterable<int, Category> $categories
     * @return iterable<int, Category>
     */
    private function attachUrlsToTree(iterable $categories): iterable
    {
        foreach ($categories as $cat) {
            $cat->setAttribute('url', $this->categoryService->buildUrl($cat));

            $totalCount = (int) ($cat->count ?? 0);

            if ($cat->relationLoaded('children') && $cat->children->isNotEmpty()) {
                $this->attachUrlsToTree($cat->children);
                foreach ($cat->children as $child) {
                    $totalCount += (int) ($child->count ?? 0);
                }
            }

            $cat->setAttribute('count', $totalCount);
        }

        return $categories;
    }

}
