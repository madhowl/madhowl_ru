<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property BookType $type
 * @property int $author_id
 * @property string $title
 * @property string $slug
 * @property string|null $subtitle
 * @property string|null $annotation
 * @property string|null $cover_path
 * @property BookStatus $status
 * @property Carbon|null $published_at
 * @property int $sort_order
 * @property string|null $meta_description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $author
 * @property-read Collection<int, BookChapter> $chapters
 * @property-read int|null $chapters_count
 * @property-read string $image
 * @property-read string $alt
 * @property-read string $date
 * @method static Builder<static> published()
 */
class Book extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'type',
        'author_id',
        'title',
        'slug',
        'subtitle',
        'annotation',
        'cover_path',
        'status',
        'published_at',
        'sort_order',
        'meta_description',
    ];

    protected $casts = [
        'type' => BookType::class,
        'status' => BookStatus::class,
        'published_at' => 'datetime',
        'sort_order' => 'integer',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function chapters(): HasMany
    {
        $relation = $this->hasMany(BookChapter::class, 'book_id');
        $relation->orderBy('sort_order');
        $relation->orderBy('id');

        return $relation;
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', BookStatus::Published->value)
            ->where(function (Builder $query): void {
                $query->whereNull('published_at')
                    ->orWhere('published_at', '<=', Carbon::now());
            });
    }

    public function isScheduled(): bool
    {
        return $this->status === BookStatus::Published
            && $this->published_at instanceof Carbon
            && $this->published_at->isFuture();
    }

    public function isLive(): bool
    {
        return $this->status === BookStatus::Published
            && ($this->published_at === null || $this->published_at->lte(Carbon::now()));
    }

    public function url(): string
    {
        return '/books/' . $this->slug;
    }

    public function getImageAttribute(): string
    {
        return $this->cover_path ?: 'images/default-cover.jpg';
    }

    public function getAltAttribute(): string
    {
        return (string) $this->title;
    }

    public function getDateAttribute(): string
    {
        return $this->published_at?->format('d.m.Y') ?? '';
    }
}
