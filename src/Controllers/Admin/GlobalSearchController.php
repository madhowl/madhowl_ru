<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Services\AdminAttentionService;
use App\Services\AdminSearchService;
use App\Services\AuthService;
use App\Views\FrontView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class GlobalSearchController extends AbstractAdminController
{
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly AdminSearchService $searchService,
        ?AdminAttentionService $attentionService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, null, $attentionService);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams()['q'] ?? '';
        $result = $this->searchService->search(is_string($query) ? $query : '');

        return $this->adminView('pages/admin/search.html.twig', [
            'active_nav' => 'search',
            'page_title' => 'Поиск',
            'page_subtitle' => $result['query'] !== ''
                ? 'Результаты по запросу «' . $result['query'] . '»'
                : 'Поиск по статьям, книгам, главам, страницам, категориям и тегам',
            'search_query' => $result['query'],
            'query' => $result['query'],
            'groups' => $result['groups'],
            'total' => $result['total'],
            'has_more' => $result['has_more'],
            'limit' => AdminSearchService::DEFAULT_LIMIT,
        ]);
    }
}
