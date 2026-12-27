<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class BlogController extends AbstractFrontController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly PaginationPresenter $paginationPresenter,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $page = $this->currentPage($request);
        $articlesPage = $this->articleRepository->paginatePublished($page, 10);
        $this->categoryService->attachCategoryDataToArticles($articlesPage->items);

        $pagination = $this->paginationPresenter->present(
            page: $articlesPage,
            path: '/blog',
            query: $this->queryWithoutPage($request),
        );

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог'],
        ];

        $html = $this->frontView->blogPage($this->frontContext([
            'page_meta' => $this->seoService->forPage(
                $request,
                $this->seoService->title('Блог'),
                'Статьи и практические заметки о веб-разработке, PHP, архитектуре и базах данных.',
                null,
                'website',
                $breadcrumbs,
            ),
            'breadcrumbs' => $breadcrumbs,
            'posts' => $articlesPage->items,
            'pagination' => $pagination,
            'active_nav' => 'blog',
        ]));

        return $this->responseWrapper($html);
    }
}
