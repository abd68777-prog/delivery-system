<?php

namespace App\Http\Resources;

use App\Models\CustomerAddress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CustomerAddress
 */
class AddressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'label' => $this->label,
            'text' => $this->text,
            'area' => $this->area === null ? null : ['id' => $this->area->id, 'name' => $this->area->name],
            'is_hidden' => $this->is_hidden,
            'last_used_at' => $this->last_used_at,
        ];
    }
}
