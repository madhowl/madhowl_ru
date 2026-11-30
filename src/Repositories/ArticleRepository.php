<?php

namespace App\Repositories;

use App\Mappers\ArticleMapper;

class ArticleRepository
{
    private ArticleMapper $articleMapper;

    public function __construct(ArticleMapper $articleMapper)
    {
        $this->articleMapper = $articleMapper;
    }
}