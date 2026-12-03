<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class TagController extends AbstractFrontController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly PaginationPresenter $paginationPresenter,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView);
    }

    /**
     * @param array{slug?: string} $args
     * @throws NotFoundException
     */
    public function show(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $slug = trim($args['slug'] ?? '');
        if ($slug === '') {
            throw new NotFoundException('Тег не указан.');
        }

        $tag = $this->tagRepository->findBySlug($slug);
        if ($tag === null) {
            throw new NotFoundException('Тег не найден.');
        }

        $page = $this->currentPage($request);
        $articlesPage = $this->articleRepository->paginatePublishedByTagId($tag->id, $page, 10);
        $this->categoryService->attachCategoryDataToArticles($articlesPage->items);

        $pagination = $this->paginationPresenter->present(
            page: $articlesPage,
            path: '/tags/' . $tag->slug,
            query: $this->queryWithoutPage($request),
        );

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог', 'url' => '/blog'],
            ['label' => 'Тег: ' . $tag->name],
        ];

        $html = $this->frontView->tagPage($this->frontContext([
            'tag' => $tag,
            'breadcrumbs' => $breadcrumbs,
            'posts' => $articlesPage->items,
            'pagination' => $pagination,
            'active_nav' => 'blog',
        ]));

        return $this->responseWrapper($html);
    }

    /**
     * @param array{slug?: string} $args
     */
    public function legacyRedirect(ServerRequestInterface $request, array $args): ResponseInterface
    {
        $slug = trim($args['slug'] ?? '');

        return $this->redirect('/tags/' . rawurlencode($slug), 301);
    }
}
