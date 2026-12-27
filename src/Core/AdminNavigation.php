<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\User;

final class AdminNavigation
{
    /** @var list<string> */
    private const array ADMIN_ONLY_KEYS = [
        'users',
        'redirects',
        'settings',
        'system',
        'audit',
    ];

    /**
     * @param list<array{key: string, label: string, url: string, icon: string}> $items
     * @return list<array{key: string, label: string, url: string, icon: string}>
     */
    public static function filter(array $items, ?User $user): array
    {
        if ($user?->isAdmin()) {
            return $items;
        }

        return array_values(array_filter(
            $items,
            static fn(array $item): bool => !in_array($item['key'], self::ADMIN_ONLY_KEYS, true),
        ));
    }

    public static function isAdminOnly(string $key): bool
    {
        return in_array($key, self::ADMIN_ONLY_KEYS, true);
    }
}
