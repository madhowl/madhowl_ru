<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ViewTarget $viewable_type
 * @property int $viewable_id
 * @property string $viewed_on
 * @property int $view_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ContentView extends Model
{
    protected $fillable = [
        'viewable_type',
        'viewable_id',
        'viewed_on',
        'view_count',
    ];

    protected $casts = [
        'viewable_type' => ViewTarget::class,
        'view_count' => 'integer',
    ];
}
