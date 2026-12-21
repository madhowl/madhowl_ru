<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Article;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\Category;
use App\Models\Page;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;

final class AdminSearchRepository
{
    /**
     * @return Collection<int, Article>
     */
    public function searchArticles(string $term, int $limit): Collection
    {
        $pattern = $this->likePattern($term);

        return Article::withTrashed()
            ->where(function (Builder $query) use ($pattern): void {
                $this->applyLike($query, ['title', 'slug', 'excerpt', 'content'], $pattern);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'title', 'slug', 'status', 'published_at', 'updated_at', 'deleted_at']);
    }

    /**
     * @return Collection<int, Book>
     */
    public function searchBooks(string $term, int $limit): Collection
    {
        $pattern = $this->likePattern($term);

        return Book::withTrashed()
            ->where(function (Builder $query) use ($pattern): void {
                $this->applyLike(
                    $query,
                    ['title', 'slug', 'subtitle', 'annotation', 'meta_description'],
                    $pattern
                );
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'type', 'title', 'slug', 'status', 'published_at', 'updated_at', 'deleted_at']);
    }

    /**
     * @return Collection<int, BookChapter>
     */
    public function searchChapters(string $term, int $limit): Collection
    {
        $pattern = $this->likePattern($term);

        return BookChapter::withTrashed()
            ->with(['book' => static function (Relation $relation): void {
                $relation->getQuery()
                    ->withoutGlobalScope(SoftDeletingScope::class)
                    ->select(['id', 'title', 'slug', 'status', 'published_at', 'deleted_at']);
            }])
            ->where(function (Builder $query) use ($pattern): void {
                $this->applyLike($query, ['title', 'slug', 'content'], $pattern);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'book_id', 'title', 'slug', 'updated_at', 'deleted_at']);
    }

    /**
     * @return Collection<int, Page>
     */
    public function searchPages(string $term, int $limit): Collection
    {
        $pattern = $this->likePattern($term);

        return Page::withTrashed()
            ->where(function (Builder $query) use ($pattern): void {
                $this->applyLike($query, ['title', 'slug', 'content', 'meta_description'], $pattern);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'title', 'slug', 'updated_at', 'deleted_at']);
    }

    /**
     * @return Collection<int, Category>
     */
    public function searchCategories(string $term, int $limit): Collection
    {
        $pattern = $this->likePattern($term);

        return Category::query()
            ->where(function (Builder $query) use ($pattern): void {
                $this->applyLike($query, ['name', 'slug', 'description', 'meta_title', 'meta_description'], $pattern);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'parent_id', 'name', 'slug', 'updated_at']);
    }

    /**
     * @return Collection<int, Tag>
     */
    public function searchTags(string $term, int $limit): Collection
    {
        $pattern = $this->likePattern($term);

        return Tag::query()
            ->where(function (Builder $query) use ($pattern): void {
                $this->applyLike($query, ['name', 'slug', 'description', 'meta_title', 'meta_description'], $pattern);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'name', 'slug', 'updated_at']);
    }

    /**
     * @param array<int, string> $columns
     */
    private function applyLike(Builder $query, array $columns, string $pattern): void
    {
        $first = array_shift($columns);

        if ($first === null) {
            return;
        }

        $query->whereRaw($first . " LIKE ? ESCAPE '!'", [$pattern]);

        foreach ($columns as $column) {
            $query->orWhereRaw($column . " LIKE ? ESCAPE '!'", [$pattern]);
        }
    }

    private function likePattern(string $term): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);

        return '%' . $escaped . '%';
    }
}
