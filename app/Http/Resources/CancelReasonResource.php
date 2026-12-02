<?php

namespace App\Http\Resources;

use App\Models\CancelReason;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CancelReason
 */
class CancelReasonResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'text' => $this->text,
            'is_active' => $this->is_active,
        ];
    }
}
