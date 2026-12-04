<?php

namespace App\Http\Resources;

use App\Models\InvoicePrint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One print or PDF download (openapi: InvoicePrint). Load "user" before.
 *
 * @mixin InvoicePrint
 */
class InvoicePrintResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'type' => $this->type,
            // invoice_prints.user_id is NOT NULL with a foreign key: always a user.
            'user' => ['id' => $this->user->id, 'name' => $this->user->name],
            'is_duplicate' => $this->is_duplicate,
            'printed_at' => $this->created_at,
        ];
    }
}
