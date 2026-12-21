<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $revisionable_type
 * @property int $revisionable_id
 * @property int $revision_number
 * @property array<string, mixed> $snapshot
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ContentRevision extends Model
{
    protected $fillable = [
        'revisionable_type',
        'revisionable_id',
        'revision_number',
        'snapshot',
    ];

    protected $casts = [
        'revisionable_id' => 'integer',
        'revision_number' => 'integer',
        'snapshot' => 'array',
    ];
}
