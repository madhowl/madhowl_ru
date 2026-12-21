<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\ContentRevision;
use Illuminate\Database\Eloquent\Collection;

final class ContentRevisionRepository
{
    public function findLatest(string $type, int $id): ?ContentRevision
    {
        $revisionNumber = ContentRevision::query()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', $id)
            ->max('revision_number');

        if (!is_numeric($revisionNumber)) {
            return null;
        }

        return ContentRevision::query()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', $id)
            ->where('revision_number', (int) $revisionNumber)
            ->first();
    }

    /**
     * @return Collection<int, ContentRevision>
     */
    public function findAllFor(string $type, int $id): Collection
    {
        return ContentRevision::query()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', $id)
            ->orderByDesc('revision_number')
            ->get();
    }

    public function findFor(string $type, int $id, int $revisionId): ?ContentRevision
    {
        return ContentRevision::query()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', $id)
            ->find($revisionId);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function createRevision(string $type, int $id, array $snapshot): ContentRevision
    {
        $connection = (new ContentRevision())->getConnection();

        return $connection->transaction(static function () use ($type, $id, $snapshot): ContentRevision {
            $latest = ContentRevision::query()
                ->where('revisionable_type', $type)
                ->where('revisionable_id', $id)
                ->max('revision_number');

            return ContentRevision::query()->create([
                'revisionable_type' => $type,
                'revisionable_id' => $id,
                'revision_number' => (int) $latest + 1,
                'snapshot' => $snapshot,
            ]);
        });
    }

    public function deleteFor(string $type, int $id): void
    {
        ContentRevision::query()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', $id)
            ->delete();
    }

    public function countFor(string $type, int $id): int
    {
        return ContentRevision::query()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', $id)
            ->count();
    }
}
