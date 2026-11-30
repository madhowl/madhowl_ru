<?php

namespace App\Services;

use App\Repositories\ArticleRepository;

class FrontService
{
    private ArticleRepository $articleRepository;

    public function __construct(ArticleRepository $articleRepository)
    {
        $this->articleRepository = $articleRepository;
    }
}
