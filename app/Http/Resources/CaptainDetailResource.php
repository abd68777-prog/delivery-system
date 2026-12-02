<?php

namespace App\Http\Resources;

use App\Models\Captain;
use Illuminate\Http\Request;

/**
 * The captain's file (openapi: CaptainDetail): the captain with status, the
 * open orders and the absence history (newest first). Load "absences" and
 * "openOrders.captain" before.
 *
 * @mixin Captain
 */
class CaptainDetailResource extends CaptainResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'open_orders' => OrderListItemResource::collection($this->resource->openOrders),
            'absences' => AbsenceResource::collection($this->whenLoaded('absences')),
        ];
    }
}
