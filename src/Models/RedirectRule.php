<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $source_path
 * @property string $target_url
 * @property int $status_code
 * @property bool $is_active
 * @property int $hits
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RedirectRule extends Model
{
    protected $table = 'redirects';

    protected $fillable = [
        'source_path',
        'target_url',
        'status_code',
        'is_active',
        'hits',
    ];

    protected $casts = [
        'status_code' => 'integer',
        'is_active' => 'boolean',
        'hits' => 'integer',
    ];
}
