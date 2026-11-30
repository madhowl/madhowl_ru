<?php

namespace App\Models;

final class Article
{
    public function __construct(
        public ?int                $id,
        public int                 $authorId,
        public string              $title,
        public string              $slug,
        public ?string             $excerpt,
        public ?string             $content,
        public ?string             $coverPath,
        public ArticleStatus       $status,
        public ?\DateTimeImmutable $publishedAt,
        public \DateTimeImmutable  $createdAt,
        public \DateTimeImmutable  $updatedAt,
    ) {
    }
}
