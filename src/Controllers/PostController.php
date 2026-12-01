<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ArticleRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Views\FrontView;
use Laminas\Diactoros\Response;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PostController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly CategoryRepository $categoryRepository,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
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
            throw new NotFoundException('Статья не указана.');
        }

        $article = $this->articleRepository->findPublishedBySlug($slug);
        if ($article === null) {
            throw new NotFoundException('Статья не найдена.');
        }

        $this->categoryService->attachCategoryDataToArticles([$article]);

        // Формируем хлебные крошки: Главная -> Блог -> [Цепочка предков основной категории] -> Статья
        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог', 'url' => '/blog'],
        ];

        $primaryCategory = $article->categories->first();
        if ($primaryCategory !== null) {
            $ancestors = $this->categoryRepository->getAncestors($primaryCategory);
            foreach ($ancestors as $ancestor) {
                $breadcrumbs[] = [
                    'label' => $ancestor->name,
                    'url' => $this->categoryService->buildUrl($ancestor),
                ];
            }
        }

        $breadcrumbs[] = ['label' => $article->title];

        $html = $this->frontView->postPage([
            'post' => $article,
            'breadcrumbs' => $breadcrumbs,
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ]);

        return $this->responseWrapper($html);
    }
}
