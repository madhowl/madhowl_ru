<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\PaginationPresenter;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Views\FrontView;
use Laminas\Diactoros\Response;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class TagController
{
    public function __construct(
        private readonly TagRepository $tagRepository,
        private readonly ArticleRepository $articleRepository,
        private readonly CategoryService $categoryService,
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

        $queryParams = $request->getQueryParams();
        $page = max(1, (int) ($queryParams['page'] ?? 1));

        $articlesPage = $this->articleRepository->paginatePublishedByTagId($tag->id, $page, 10);
        $this->categoryService->attachCategoryDataToArticles($articlesPage->items);

        $pagination = $this->paginationPresenter->present(
            page: $articlesPage,
            path: '/tags/' . $tag->slug,
            query: array_diff_key($queryParams, ['page' => true]),
        );

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог', 'url' => '/blog'],
            ['label' => 'Тег: ' . $tag->name],
        ];

        $html = $this->frontView->tagPage([
            'tag' => $tag,
            'breadcrumbs' => $breadcrumbs,
            'posts' => $articlesPage->items,
            'pagination' => $pagination,
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }
}
