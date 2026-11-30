<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Article;
use Illuminate\Database\Eloquent\Collection;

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

    /** @return Collection<int, Article> */
    public function findPublishedPaginated(int $limit, int $offset): Collection
    {
        return Article::query()
            ->published()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get();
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
