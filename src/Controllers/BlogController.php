<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Views\FrontView;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BlogController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly CategoryService $categoryService,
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

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $page = max(1, (int) ($queryParams['page'] ?? 1));

        $articlesPage = $this->articleRepository->paginatePublished($page, 10);
        $this->categoryService->attachCategoryDataToArticles($articlesPage->items);

        $pagination = $this->paginationPresenter->present(
            page: $articlesPage,
            path: '/blog',
            query: array_diff_key($queryParams, ['page' => true]),
        );

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог'],
        ];

        $html = $this->frontView->blogPage([
            'breadcrumbs' => $breadcrumbs,
            'posts' => $articlesPage->items,
            'pagination' => $pagination,
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }
}
