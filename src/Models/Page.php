<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string|null $content
 * @property string|null $meta_description
 * @property bool $show_in_footer
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class Page extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'title',
        'slug',
        'content',
        'meta_description',
        'show_in_footer',
        'sort_order',
    ];

    protected $casts = [
        'show_in_footer' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function url(): string
    {
        return '/pages/' . $this->slug;
    }
}
