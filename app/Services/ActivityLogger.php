<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes the activity log (SRS §4.8): every change with who did it and when,
 * both taken from the server. Must be called inside the same database
 * transaction that changes the data, so the change and its log entry are
 * saved together or not at all:
 *
 *     DB::transaction(function () use ($order, $logger) {
 *         $order->update([...]);
 *         $logger->logChanges($order);
 *     });
 */
class ActivityLogger
{
    /**
     * Fields that never go into before/after: timestamps and technical
     * columns that mean nothing on the log screen (the id is the line's
     * entity_id, client_uuid only stops double saves, clerk_id is the sign-in
     * link, is_modified follows fee_modified / share_modified).
     */
    private const IGNORED = ['id', 'created_at', 'updated_at', 'client_uuid', 'clerk_id', 'is_modified'];

    public function __construct(private readonly ActivityTexts $texts) {}

    /**
     * Log an event on a model. before/after should hold only the changed fields.
     * $by is who did it when the caller knows it (an order transition always
     * has a user); otherwise the authenticated user, or null for the system.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function log(Model $entity, ActivityEvent $event, ?array $before = null, ?array $after = null, ?User $by = null): ActivityLog
    {
        $type = $this->entityTypeOf($entity);

        return $this->write(
            $type,
            (int) $entity->getKey(),
            $event,
            $before,
            $after,
            $type === EntityType::Order ? $entity->getAttribute('number') : null,
            $by,
        );
    }

    /**
     * Log a change that is not a single model, e.g. the settings screen.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function logFor(EntityType $type, ?int $entityId, ActivityEvent $event, ?array $before = null, ?array $after = null, ?int $orderNumber = null): ActivityLog
    {
        return $this->write($type, $entityId, $event, $before, $after, $orderNumber);
    }

    /**
     * Log a newly created model with its attributes.
     */
    public function logCreated(Model $entity, ?User $by = null): ActivityLog
    {
        return $this->log($entity, ActivityEvent::Created, null, $this->withoutIgnored($entity->attributesToArray()), $by);
    }

    /**
     * Log the fields a model's last save() changed: before and after hold only those.
     * Returns null when nothing changed.
     */
    public function logChanges(Model $entity, ActivityEvent $event = ActivityEvent::Updated): ?ActivityLog
    {
        $changed = array_keys($this->withoutIgnored($entity->getChanges()));

        if ($changed === []) {
            return null;
        }

        // Cast values on both sides (true, not 1; "staff", not an enum object),
        // whatever the database driver returned.
        $previous = (clone $entity)->setRawAttributes($entity->getPrevious() + $entity->getAttributes());
        $before = array_intersect_key($previous->attributesToArray(), array_flip($changed));
        $after = array_intersect_key($entity->attributesToArray(), array_flip($changed));

        return $this->log($entity, $event, $before, $after);
    }

    /**
     * Keep only the keys whose values differ between before and after.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function diff(array $before, array $after): array
    {
        $changed = array_keys(array_filter(
            $after + array_fill_keys(array_keys($before), null),
            fn ($value, $key) => ($before[$key] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));

        return [
            array_intersect_key($before, array_flip($changed)),
            array_intersect_key($after, array_flip($changed)),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function write(EntityType $type, ?int $entityId, ActivityEvent $event, ?array $before, ?array $after, mixed $orderNumber, ?User $by = null): ActivityLog
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('ActivityLogger must be called inside the database transaction that changes the data.');
        }

        return ActivityLog::create([
            'entity_type' => $type,
            'entity_id' => $entityId,
            'order_number' => is_numeric($orderNumber) ? (int) $orderNumber : null,
            'event' => $event,
            'before' => $before === [] ? null : $before,
            'after' => $after === [] ? null : $after,
            // The names behind the ids (captain, address, reason...), as they are now.
            'texts' => $this->texts->describe($before ?? [], $after ?? []),
            'user_id' => $by->id ?? Auth::id(), // null for system actions
        ]);
    }

    private function entityTypeOf(Model $entity): EntityType
    {
        return EntityType::tryFrom($entity->getMorphClass())
            ?? throw new LogicException('No activity log entity type for '.$entity::class.'; add it to the morph map in AppServiceProvider.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function withoutIgnored(array $attributes): array
    {
        return array_diff_key($attributes, array_flip(self::IGNORED));
    }
}
