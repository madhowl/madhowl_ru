<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Models\Article;

final class ArticleRepository
{
    public function findById(int $id): ?Article
    {
        return Article::query()
            ->with(['author', 'categories', 'tags'])
            ->find($id);
    }

    public function findPublishedBySlug(string $slug): ?Article
    {
        return Article::query()
            ->published()
            ->with(['author', 'categories', 'tags'])
            ->where('slug', $slug)
            ->first();
    }

    public function paginatePublished(int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);
        $total = $this->countPublished();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = Article::query()
            ->published()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    public function countPublished(): int
    {
        return Article::query()->published()->count();
    }

    /**
     * @param int[]|null $categoryIds
     * @param int[]|null $tagIds
     */
    public function save(Article $article, ?array $categoryIds = null, ?array $tagIds = null): void
    {
        $article->getConnection()->transaction(function () use ($article, $categoryIds, $tagIds): void {
            $article->save();

            if ($categoryIds !== null) {
                $article->categories()->sync($categoryIds);
            }

            if ($tagIds !== null) {
                $article->tags()->sync($tagIds);
            }
        });
    }

    public function delete(Article $article): void
    {
        $article->delete();
    }
}
