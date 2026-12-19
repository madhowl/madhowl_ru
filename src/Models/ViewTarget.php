<?php

declare(strict_types=1);

namespace App\Models;

enum ViewTarget: string
{
    case Article = 'article';
    case Book = 'book';
    case Chapter = 'chapter';

    public function label(): string
    {
        return match ($this) {
            self::Article => 'Статья',
            self::Book => 'Книга',
            self::Chapter => 'Глава',
        };
    }
}
