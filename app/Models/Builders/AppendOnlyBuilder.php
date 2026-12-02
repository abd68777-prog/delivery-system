<?php

namespace App\Models\Builders;

use App\Exceptions\ActivityLogIsAppendOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Blocks bulk changes (Model::query()->update() / delete()), which skip
 * model events.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class AppendOnlyBuilder extends Builder
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): int
    {
        throw ActivityLogIsAppendOnly::forOperation('update');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        throw ActivityLogIsAppendOnly::forOperation('upsert');
    }

    public function delete(): mixed
    {
        throw ActivityLogIsAppendOnly::forOperation('delete');
    }

    public function forceDelete(): mixed
    {
        throw ActivityLogIsAppendOnly::forOperation('delete');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): int
    {
        throw ActivityLogIsAppendOnly::forOperation('update');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): int
    {
        throw ActivityLogIsAppendOnly::forOperation('update');
    }
}
