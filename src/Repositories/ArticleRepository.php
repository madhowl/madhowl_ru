<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination\Page;
use App\Models\Article;
use Illuminate\Support\Collection;

final class ArticleRepository
{
    public function findById(int $id): ?Article
    {
        return Article::query()->find($id);
    }

    public function findPublishedBySlug(string $slug): ?Article
    {
        return Article::query()
            ->published()
            ->with(['author', 'categories', 'tags'])
            ->where('slug', $slug)
            ->first();
    }

    public function countPublished(): int
    {
        return Article::query()
            ->published()
            ->count();
    }

    public function paginatePublished(int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);
        $total = $this->countPublished();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = Article::query()
            ->published()
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * @param array<int, int> $categoryIds
     */
    public function paginatePublishedByCategoryIds(array $categoryIds, int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);

        if ($categoryIds === []) {
            return new Page(new Collection(), 0, $perPage, 1);
        }

        $baseQuery = Article::query()
            ->published()
            ->whereHas('categories', fn ($query) => $query->whereIn('categories.id', $categoryIds));

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    public function paginatePublishedByTagId(int $tagId, int $page = 1, int $perPage = 10): Page
    {
        $perPage = max(1, $perPage);

        $baseQuery = Article::query()
            ->published()
            ->whereHas('tags', fn ($query) => $query->where('tags.id', $tagId));

        $total = (clone $baseQuery)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        $items = $baseQuery
            ->with(['author', 'categories'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return new Page($items, $total, $perPage, $page);
    }

    /**
     * @param array<int, int>|null $categoryIds
     * @param array<int, int>|null $tagIds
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
