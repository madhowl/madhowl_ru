<?php

declare(strict_types=1);

namespace App\Models;

enum BookType: string
{
    case Book = 'book';
    case Textbook = 'textbook';

    public function label(): string
    {
        return match ($this) {
            self::Book => 'Книга',
            self::Textbook => 'Учебник',
        };
    }
}
