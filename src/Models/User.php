<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password_hash
 * @property UserRole $role
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Article> $articles
 * @property-read Collection<int, Book> $books
 * @property-read int|null $articles_count
 * @property-read int|null $books_count
 */
class User extends Model
{
    protected $fillable = [
        'name',
        'email',
        'password_hash',
        'role',
    ];

    protected $attributes = [
        'role' => 'admin',
    ];

    protected $casts = [
        'role' => UserRole::class,
    ];

    protected $hidden = [
        'password_hash',
    ];

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function roleLabel(): string
    {
        $role = $this->role;

        return $role instanceof UserRole ? $role->label() : UserRole::from((string) $role)->label();
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class, 'author_id');
    }

    public function books(): HasMany
    {
        return $this->hasMany(Book::class, 'author_id');
    }
}
