<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\NotFoundLog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

final class NotFoundLogRepository
{
    public function findById(int $id): ?NotFoundLog
    {
        return NotFoundLog::query()->find($id);
    }

    public function findByPath(string $path): ?NotFoundLog
    {
        return NotFoundLog::query()->where('path', $path)->first();
    }

    /** @return Collection<int, NotFoundLog> */
    public function findAll(): Collection
    {
        return NotFoundLog::query()
            ->orderByDesc('last_seen_at')
            ->orderByDesc('hits')
            ->orderBy('path')
            ->get();
    }

    public function recordVisit(string $path, Carbon $at): NotFoundLog
    {
        $log = NotFoundLog::query()->where('path', $path)->first();

        if ($log === null) {
            $log = new NotFoundLog();
            $log->path = $path;
            $log->hits = 1;
            $log->last_seen_at = $at;
            $this->save($log);

            return $log;
        }

        $log->hits = (int) $log->hits + 1;
        $log->last_seen_at = $at;
        $this->save($log);

        return $log;
    }

    public function save(NotFoundLog $log): void
    {
        $log->save();
    }

    public function delete(NotFoundLog $log): void
    {
        $log->delete();
    }

    public function clear(): int
    {
        return NotFoundLog::query()->delete();
    }
}
