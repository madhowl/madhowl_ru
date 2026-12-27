<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Models\Category;
use App\Repositories\ArticleRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CategoryController extends AbstractFrontController
{
    public function __construct(
        private readonly CategoryRepository $categoryRepository,
        private readonly ArticleRepository $articleRepository,
        private readonly PaginationPresenter $paginationPresenter,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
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

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог', 'url' => '/blog'],
        ];

        foreach ($this->categoryService->getAncestors($category) as $ancestor) {
            if ($ancestor->id === $category->id) {
                $breadcrumbs[] = ['label' => 'Категория: ' . $ancestor->name];
            } else {
                $breadcrumbs[] = [
                    'label' => $ancestor->name,
                    'url' => $this->categoryService->buildUrl($ancestor),
                ];
            }
        }

        $children = $category->children->map(fn(Category $child): array => [
            'id' => $child->id,
            'name' => $child->name,
            'url' => $this->categoryService->buildUrl($child),
        ])->all();

        $page = $this->currentPage($request);
        $categoryIds = $this->categoryService->getDescendantIdsWithSelf($category);
        $articlesPage = $this->articleRepository->paginatePublishedByCategoryIds($categoryIds, $page, 10);
        $this->categoryService->attachCategoryDataToArticles($articlesPage->items);

        $pagination = $this->paginationPresenter->present(
            page: $articlesPage,
            path: $this->categoryService->buildUrl($category),
            query: $this->queryWithoutPage($request),
        );

        $metaTitle = trim((string) ($category->meta_title ?? ''));
        $metaDescription = trim((string) ($category->meta_description ?? ''));

        $html = $this->frontView->categoryPage($this->frontContext([
            'page_meta' => $this->seoService->forPage(
                $request,
                $metaTitle !== ''
                    ? $metaTitle
                    : $this->seoService->title('Категория: ' . $category->name),
                $metaDescription !== '' ? $metaDescription : (string) ($category->description ?? ''),
                null,
                'website',
                $breadcrumbs,
            ),
            'category' => $category,
            'children' => $children,
            'breadcrumbs' => $breadcrumbs,
            'posts' => $articlesPage->items,
            'pagination' => $pagination,
            'active_nav' => 'blog',
        ]));

        return $this->responseWrapper($html);
    }
}
