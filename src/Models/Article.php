<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $author_id
 * @property string $title
 * @property string $slug
 * @property string|null $excerpt
 * @property string $content
 * @property string|null $cover_path
 * @property ArticleStatus $status
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $author
 * @property-read Collection<int, Category> $categories
 * @property-read Collection<int, Tag> $tags
 * @property-read string $image
 * @property-read string $alt
 * @property-read string $date
 * @property-read int $read_time
 * @method static Builder<static> published()
 */
class Article extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'author_id',
        'title',
        'slug',
        'excerpt',
        'content',
        'cover_path',
        'status',
        'published_at',
    ];

    protected $casts = [
        'status' => ArticleStatus::class,
        'published_at' => 'datetime',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'article_category', 'article_id', 'category_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'article_tag', 'article_id', 'tag_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', ArticleStatus::Published->value)
            ->where(function (Builder $query): void {
                $query->whereNull('published_at')
                    ->orWhere('published_at', '<=', Carbon::now());
            });
    }

    public function isScheduled(): bool
    {
        return $this->status === ArticleStatus::Published
            && $this->published_at instanceof Carbon
            && $this->published_at->isFuture();
    }

    public function isLive(): bool
    {
        return $this->status === ArticleStatus::Published
            && ($this->published_at === null || $this->published_at->lte(Carbon::now()));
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

    public function getReadTimeAttribute(): int
    {
        $plainText = trim(strip_tags((string) $this->content));
        $words = count(preg_split('/\s+/u', $plainText, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return max(1, (int) ceil($words / 180));
    }
}
