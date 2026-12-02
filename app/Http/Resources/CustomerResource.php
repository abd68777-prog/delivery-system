<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer (openapi: Customer). With its addresses loaded it is a
 * CustomerDetail: the addresses in the order they were loaded.
 *
 * @mixin Customer
 */
class CustomerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mobile' => $this->mobile,
            'orders_count' => (int) ($this->orders_count ?? 0),
            'created_at' => $this->created_at,
            'addresses' => AddressResource::collection($this->whenLoaded('addresses')),
        ];
    }
}
