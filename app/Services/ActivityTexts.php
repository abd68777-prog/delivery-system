<?php

namespace App\Services;

use App\Models\Area;
use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The readable text of logged fields that hold the id of another record, so
 * the activity log reads the captain's name instead of "captain_id: 7". Taken when the
 * line is written: renaming the captain later does not change old lines.
 * One query per kind of record, whatever the number of fields.
 */
class ActivityTexts
{
    /**
     * Field => [model, column with the text]. A null model writes "#id".
     *
     * @var array<string, array{0: class-string<Model>|null, 1: string|null}>
     */
    private const FIELDS = [
        'captain_id' => [Captain::class, 'name'],
        'customer_id' => [Customer::class, 'name'],
        'user_id' => [User::class, 'name'],
        'created_by' => [User::class, 'name'],
        'recorded_by' => [User::class, 'name'],
        'received_by' => [User::class, 'name'],
        'cancelled_by' => [User::class, 'name'],
        'address_id' => [CustomerAddress::class, 'text'],
        'area_id' => [Area::class, 'name'],
        'cancel_reason_id' => [CancelReason::class, 'text'],
        'locked_by_payment_id' => [null, null],
        'print_id' => [null, null],
    ];

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{before: string|null, after: string|null}>|null
     */
    public function describe(array $before, array $after): ?array
    {
        $fields = array_intersect_key(self::FIELDS, $before + $after);

        if ($fields === []) {
            return null;
        }

        // The ids to look up and the column with their text, per model.
        $ids = [];
        $columns = [];

        foreach ($fields as $field => [$model, $column]) {
            if ($model === null || $column === null) {
                continue;
            }

            // A user without a name (not signed in yet) is shown by email.
            $columns[$model] = $model === User::class ? ['name', 'email'] : [$column];

            foreach ([$before[$field] ?? null, $after[$field] ?? null] as $value) {
                $id = $this->id($value);

                if ($id !== null) {
                    $ids[$model][] = $id;
                }
            }
        }

        $texts = [];

        foreach ($ids as $model => $list) {
            $texts[$model] = $model::query()
                ->whereKey(array_unique($list))
                ->get(['id', ...$columns[$model]])
                ->mapWithKeys(fn (Model $row) => [$row->getKey() => $this->textOf($row, $columns[$model])])
                ->all();
        }

        $described = [];

        foreach ($fields as $field => [$model]) {
            $described[$field] = [
                'before' => $this->text($model, $before[$field] ?? null, $texts),
                'after' => $this->text($model, $after[$field] ?? null, $texts),
            ];
        }

        return $described;
    }

    /**
     * @param  class-string<Model>|null  $model
     * @param  array<class-string<Model>, array<int, string|null>>  $texts
     */
    private function text(?string $model, mixed $value, array $texts): ?string
    {
        $id = $this->id($value);

        if ($id === null) {
            return null;
        }

        return $model === null ? "#{$id}" : ($texts[$model][$id] ?? null);
    }

    /**
     * @param  list<string>  $columns
     */
    private function textOf(Model $row, array $columns): ?string
    {
        foreach ($columns as $column) {
            $value = $row->getAttribute($column);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    private function id(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
