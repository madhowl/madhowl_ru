<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\RedirectRule;
use Illuminate\Database\Eloquent\Collection;

final class RedirectRepository
{
    public function findById(int $id): ?RedirectRule
    {
        return RedirectRule::query()->find($id);
    }

    public function findBySourcePath(string $sourcePath, ?int $ignoreId = null): ?RedirectRule
    {
        $query = RedirectRule::query()->where('source_path', $sourcePath);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        return $query->first();
    }

    public function findActiveBySourcePath(string $sourcePath): ?RedirectRule
    {
        return RedirectRule::query()
            ->where('source_path', $sourcePath)
            ->where('is_active', true)
            ->first();
    }

    /** @return Collection<int, RedirectRule> */
    public function findAll(): Collection
    {
        return RedirectRule::query()
            ->orderByDesc('is_active')
            ->orderBy('source_path')
            ->get();
    }

    /** @return array<string, string> */
    public function sourceTargetMap(?int $ignoreId = null): array
    {
        $query = RedirectRule::query();

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        $map = [];

        foreach ($query->get(['source_path', 'target_url']) as $rule) {
            $map[(string) $rule->source_path] = (string) $rule->target_url;
        }

        return $map;
    }

    public function save(RedirectRule $rule): void
    {
        $rule->save();
    }

    public function delete(RedirectRule $rule): void
    {
        $rule->delete();
    }

    public function incrementHits(int $id): void
    {
        RedirectRule::query()->whereKey($id)->increment('hits');
    }
}
