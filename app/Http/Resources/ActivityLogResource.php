<?php

namespace App\Http\Resources;

use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Lang;

/**
 * One activity log line: the event, who did it, when, and the changed
 * fields before/after, and the same fields named for display in "changes"
 * (openapi: ActivityLog).
 *
 * @mixin ActivityLog
 */
class ActivityLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entity_type' => $this->entity_type,
            'entity_id' => $this->entity_id,
            'order_number' => $this->order_number,
            'event' => $this->event,
            'before' => $this->before,
            'after' => $this->after,
            'changes' => $this->changes(),
            'user' => $this->user === null ? null : [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ],
            'created_at' => $this->created_at,
        ];
    }

    /**
     * The changed fields with their Arabic name (lang/ar/activity.php), in
     * the order they were logged; raw values, as in before / after, and for
     * a field that holds an id the text it pointed at when it was logged.
     *
     * @return list<array{field: string, label: string, before: mixed, after: mixed, before_text: string|null, after_text: string|null}>
     */
    private function changes(): array
    {
        $before = $this->before ?? [];
        $after = $this->after ?? [];
        $texts = $this->texts ?? [];
        $changes = [];

        foreach (array_keys($before + $after) as $field) {
            $field = (string) $field;
            $key = "activity.fields.{$field}";

            $changes[] = [
                'field' => $field,
                'label' => Lang::has($key) ? (string) __($key) : $field,
                'before' => $before[$field] ?? null,
                'after' => $after[$field] ?? null,
                'before_text' => $texts[$field]['before'] ?? null,
                'after_text' => $texts[$field]['after'] ?? null,
            ];
        }

        return $changes;
    }
}
