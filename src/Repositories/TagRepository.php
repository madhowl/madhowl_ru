<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Article;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;

final class TagRepository
{
    public function findById(int $id): ?Tag
    {
        return Tag::query()->find($id);
    }

    public function findBySlug(string $slug): ?Tag
    {
        return Tag::query()->where('slug', $slug)->first();
    }

    /** @return Collection<int, Tag> */
    public function findAll(): Collection
    {
        return Tag::query()->orderBy('name')->get();
    }

    /** @return Collection<int, Tag> */
    public function findAllWithCounts(): Collection
    {
        return Tag::query()
            ->withCount(['articles' => static function (Builder $query): void {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }])
            ->orderBy('name')
            ->get();
    }

    public function count(): int
    {
        return Tag::query()->count();
    }

    public function countEmpty(): int
    {
        return Tag::query()
            ->whereDoesntHave('articles')
            ->count();
    }

    public function countLinkedArticles(Tag $tag): int
    {
        return Article::withTrashed()
            ->whereHas('tags', static function (Builder $query) use ($tag): void {
                $query->where('tags.id', $tag->id);
            })
            ->count();
    }

    /** @return Collection<int, Tag> */
    public function findByArticleId(int $articleId): Collection
    {
        return Tag::query()
            ->whereHas('articles', fn($query) => $query->whereKey($articleId))
            ->orderBy('name')
            ->get();
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $query = Tag::query()->where('slug', $slug);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->exists();
    }

    public function save(Tag $tag): void
    {
        $tag->save();
    }

    public function delete(Tag $tag): void
    {
        $tag->delete();
    }
}
