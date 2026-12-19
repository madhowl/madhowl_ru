<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PostController extends AbstractFrontController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
        private readonly ViewService $viewService,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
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

        $this->viewService->track($request, ViewTarget::Article, (int) $article->id);
        $this->categoryService->attachCategoryDataToArticles([$article]);

        $categoryIds = $article->categories
            ->pluck('id')
            ->map(static fn($id): int => (int) $id)
            ->all();

        $relatedPosts = $this->articleRepository->findRelatedPublished((int) $article->id, $categoryIds, 3);
        $this->categoryService->attachCategoryDataToArticles($relatedPosts);

        $previousPost = $this->articleRepository->findPreviousPublished($article);
        $nextPost = $this->articleRepository->findNextPublished($article);

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Блог', 'url' => '/blog'],
        ];

        $primaryCategory = $article->categories->first();
        if ($primaryCategory !== null) {
            foreach ($this->categoryService->getAncestors($primaryCategory) as $ancestor) {
                $breadcrumbs[] = [
                    'label' => $ancestor->name,
                    'url' => $this->categoryService->buildUrl($ancestor),
                ];
            }
        }

        $breadcrumbs[] = ['label' => $article->title];

        $html = $this->frontView->postPage($this->frontContext([
            'page_meta' => $this->seoService->forArticle($request, $article, $breadcrumbs),
            'post' => $article,
            'related_posts' => $relatedPosts,
            'previous_post' => $previousPost,
            'next_post' => $nextPost,
            'share_url' => (string) $request->getUri()->withQuery(''),
            'breadcrumbs' => $breadcrumbs,
            'active_nav' => 'blog',
        ]));

        return $this->responseWrapper($html);
    }
}
