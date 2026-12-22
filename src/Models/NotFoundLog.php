<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $path
 * @property int $hits
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class NotFoundLog extends Model
{
    protected $fillable = [
        'path',
        'hits',
        'last_seen_at',
    ];

    protected $casts = [
        'hits' => 'integer',
        'last_seen_at' => 'datetime',
    ];
}
