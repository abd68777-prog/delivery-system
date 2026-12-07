<?php

namespace App\Models;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Exceptions\ActivityLogIsAppendOnly;
use App\Models\Builders\AppendOnlyBuilder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One activity log entry (SRS §4.8). Append only: created through
 * App\Services\ActivityLogger, never updated or deleted.
 *
 * @property int $id
 * @property EntityType $entity_type
 * @property int|null $entity_id
 * @property int|null $order_number
 * @property ActivityEvent $event
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property array<string, array{before: string|null, after: string|null}>|null $texts
 * @property int|null $user_id
 * @property Carbon $created_at
 */
#[UseEloquentBuilder(AppendOnlyBuilder::class)]
#[Fillable(['entity_type', 'entity_id', 'order_number', 'event', 'before', 'after', 'texts', 'user_id'])]
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entity_type' => EntityType::class,
            'event' => ActivityEvent::class,
            'before' => 'array',
            'after' => 'array',
            'texts' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw ActivityLogIsAppendOnly::forOperation('update'));
        static::deleting(fn () => throw ActivityLogIsAppendOnly::forOperation('delete'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
