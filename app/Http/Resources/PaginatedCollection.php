<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

/**
 * A paginated list in the API shape: { data: [...], meta: PaginationMeta }
 * (openapi: PaginationMeta), without Laravel's links block.
 *
 * Extend it and set $collects to the item resource; build it from
 * ->paginate(), e.g. new ActivityLogCollection($query->paginate($perPage)).
 */
abstract class PaginatedCollection extends ResourceCollection
{
    /**
     * @param  array<string, mixed>  $paginated
     * @param  array<string, mixed>  $default
     * @return array{meta: array{current_page: mixed, per_page: mixed, total: mixed, last_page: mixed}}
     */
    public function paginationInformation(Request $request, array $paginated, array $default): array
    {
        return [
            'meta' => [
                'current_page' => $paginated['current_page'],
                'per_page' => $paginated['per_page'],
                'total' => $paginated['total'],
                'last_page' => $paginated['last_page'],
            ],
        ];
    }
}
