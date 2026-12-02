<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Create a record at most once per client_uuid (orders, captain payments).
 *
 * The client generates a UUID when the form opens and sends the same one on
 * every retry (lost response, double click). The first request creates the
 * record; any later one with the same uuid gets that record back and changes
 * nothing (no second log line, no second deduction).
 *
 * A request that is refused (validation, business rule) saves nothing, so
 * the uuid stays free for the retry.
 */
class Idempotency
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  Has a unique client_uuid column.
     * @param  callable(): TModel  $create  Creates the record with this client_uuid, in its own transaction.
     * @return array{0: TModel, 1: bool} The record, and whether this call created it.
     */
    public function once(string $model, string $uuid, callable $create): array
    {
        $existing = $model::query()->where('client_uuid', $uuid)->first();

        if ($existing !== null) {
            return [$existing, false];
        }

        try {
            return [$create(), true];
        } catch (UniqueConstraintViolationException $e) {
            // The same request arrived twice at the same moment: the unique
            // index refused the second insert; return the first one's record.
            $existing = $model::query()->where('client_uuid', $uuid)->first();

            if ($existing === null) {
                throw $e;
            }

            return [$existing, false];
        }
    }
}
