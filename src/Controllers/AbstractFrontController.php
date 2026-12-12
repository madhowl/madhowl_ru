<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Views\FrontView;

abstract class AbstractFrontController extends AbstractController
{
    public function __construct(
        protected readonly CategoryService $categoryService,
        protected readonly TagRepository $tagRepository,
        protected readonly FrontView $frontView,
        protected readonly SeoService $seoService,
    ) {}

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    protected function frontContext(array $context): array
    {
        return $context + [
            'sidebar_categories' => $this->categoryService->getTreeWithUrls(),
            'tags' => $this->tagRepository->findAll(),
        ];
    }
}
