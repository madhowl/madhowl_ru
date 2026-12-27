<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly CategoryService $categoryService,
        private readonly TagRepository $tagRepository,
        private readonly FrontView $frontView,
        private readonly SeoService $seoService,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $categories = $this->categoryService->getTreeWithUrls();
        $latestPosts = $this->articleRepository->findLatestPublished(4);
        $this->categoryService->attachCategoryDataToArticles($latestPosts);
        $tags = $this->tagRepository->findAll();

        $html = $this->frontView->homePage([
            'page_meta' => $this->seoService->forPage(
                $request,
                $this->seoService->title('Блог о веб-разработке'),
                $this->seoService->siteDescription(),
            ),
            'featured_post' => $latestPosts->first(),
            'posts' => $latestPosts->slice(1)->values(),
            'categories' => $categories,
            'tags' => $tags,
            'stats' => [
                'posts' => $this->articleRepository->countPublished(),
                'categories' => $this->categoryService->countAll(),
                'tags' => $tags->count(),
            ],
            'active_nav' => 'home',
        ]);

        return $this->responseWrapper($html);
    }

    public function comingSoon(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responseWrapper($this->frontView->comingSoon());
    }

    public function dashboardRedirect(ServerRequestInterface $request): ResponseInterface
    {
        return $this->redirect('/admin', 301);
    }
}
