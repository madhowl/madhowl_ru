<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Collection;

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
    public function findByArticleId(int $articleId): Collection
    {
        return Tag::query()
            ->whereHas('articles', fn($query) => $query->whereKey($articleId))
            ->orderBy('name')
            ->get();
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
