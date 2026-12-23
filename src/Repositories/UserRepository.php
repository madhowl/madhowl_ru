<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\SoftDeletingScope;

final class UserRepository
{
    public function findById(int $id): ?User
    {
        return User::query()->find($id);
    }

    public function findByEmail(string $email): ?User
    {
        return User::query()
            ->where('email', strtolower(trim($email)))
            ->first();
    }

    /**
     * @return Collection<int, User>
     */
    public function findAllWithContentCounts(): Collection
    {
        return User::query()
            ->withCount(['articles' => static function (Builder $query): void {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }])
            ->withCount(['books' => static function (Builder $query): void {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    public function findAll(): Collection
    {
        return User::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function countAll(): int
    {
        return User::query()->count();
    }

    public function countAdmins(): int
    {
        return User::query()->where('role', 'admin')->count();
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        $query = User::query()->where('email', strtolower(trim($email)));

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->exists();
    }

    public function save(User $user): void
    {
        $user->save();
    }

    public function delete(User $user): void
    {
        $user->delete();
    }
}
