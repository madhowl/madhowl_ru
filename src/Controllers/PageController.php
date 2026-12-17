<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\PageRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;
use League\Route\Http\Exception\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class PageController extends AbstractFrontController
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        CategoryService $categoryService,
        TagRepository $tagRepository,
        FrontView $frontView,
        SeoService $seoService,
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
            throw new NotFoundException('Страница не указана.');
        }

        $page = $this->pageRepository->findBySlug($slug);
        if ($page === null) {
            throw new NotFoundException('Страница не найдена.');
        }

        $description = trim((string) ($page->meta_description ?? ''));
        if ($description === '') {
            $description = mb_substr(trim(strip_tags((string) $page->content)), 0, 200);
        }

        $breadcrumbs = [
            ['label' => 'Главная', 'url' => '/'],
            ['label' => (string) $page->title],
        ];

        $html = $this->frontView->staticPage($this->frontContext([
            'page_meta' => $this->seoService->forPage(
                $request,
                $this->seoService->title((string) $page->title),
                $description,
                null,
                'website',
                $breadcrumbs,
            ),
            'page' => $page,
            'breadcrumbs' => $breadcrumbs,
            'active_nav' => '',
        ]));

        return $this->responseWrapper($html);
    }
}
