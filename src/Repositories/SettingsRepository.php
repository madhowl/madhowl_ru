<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Setting;

final class SettingsRepository
{
    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $values = [];

        foreach (Setting::query()->pluck('value', 'name') as $name => $value) {
            if (is_string($name)) {
                $values[$name] = (string) ($value ?? '');
            }
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     */
    public function saveMany(array $values): void
    {
        if ($values === []) {
            return;
        }

        $connection = (new Setting())->getConnection();

        $connection->transaction(static function () use ($values): void {
            foreach ($values as $name => $value) {
                Setting::query()->updateOrCreate(
                    ['name' => $name],
                    ['value' => $value],
                );
            }
        });
    }
}
