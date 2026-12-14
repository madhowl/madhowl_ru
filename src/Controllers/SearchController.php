<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Pagination\Page;
use App\Core\Pagination\PaginationPresenter;
use App\Models\Article;
use App\Repositories\ArticleRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SearchService;
use App\Services\SeoService;
use App\Views\FrontView;
use Illuminate\Support\Collection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SearchController extends AbstractFrontController
{
    private const int MIN_TERM_LENGTH = 2;
    private const int MAX_TERM_LENGTH = 100;

    public function __construct(
        private readonly ArticleRepository $articleRepository,
        private readonly PaginationPresenter $paginationPresenter,
        private readonly SearchService $searchService,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
    ) {
        parent::__construct($categoryService, $tagRepository, $frontView, $seoService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $term = $this->searchTerm($request);
        $isSearch = mb_strlen($term) >= self::MIN_TERM_LENGTH;
        $resultsPage = $isSearch
            ? $this->articleRepository->paginatePublishedBySearch($term, $this->currentPage($request), 10)
            : new Page(new Collection(), 0, 10, 1);

        if ($resultsPage->items->isNotEmpty()) {
            $this->categoryService->attachCategoryDataToArticles($resultsPage->items);
        }

        $results = [];

        /** @var Article $article */
        foreach ($resultsPage->items as $article) {
            $results[] = [
                'post' => $article,
                'snippet' => $this->searchService->snippet($article, $term),
            ];
        }

        $pagination = $this->paginationPresenter->present(
            page: $resultsPage,
            path: '/search',
            query: $term === '' ? [] : ['q' => $term],
        );

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => 'Поиск'],
        ];

        $html = $this->frontView->searchPage($this->frontContext([
            'page_meta' => $this->seoService->forPage(
                $request,
                $this->seoService->title($term === '' ? 'Поиск' : 'Поиск: ' . $term),
                'Поиск по опубликованным статьям блога: заголовки, описания и текст.',
                null,
                'website',
                $breadcrumbs,
            ),
            'breadcrumbs' => $breadcrumbs,
            'search_query' => $term,
            'results' => $results,
            'pagination' => $pagination,
            'total' => $resultsPage->total,
            'is_search' => $isSearch,
            'min_length' => self::MIN_TERM_LENGTH,
            'active_nav' => '',
        ]));

        return $this->responseWrapper($html);
    }

    private function searchTerm(ServerRequestInterface $request): string
    {
        $query = $request->getQueryParams();
        $term = is_string($query['q'] ?? null) ? $query['q'] : '';
        $term = (string) preg_replace('/\s+/u', ' ', $term);

        return mb_substr(trim($term), 0, self::MAX_TERM_LENGTH);
    }
}
