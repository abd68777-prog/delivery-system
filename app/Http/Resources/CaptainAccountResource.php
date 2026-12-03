<?php

namespace App\Http\Resources;

use App\Models\Captain;
use App\Services\BalanceService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A captain's account on the accounting screen (openapi:
 * CaptainAccountSummary). Load it with BalanceService::withAccount() / load().
 *
 * @mixin Captain
 */
class CaptainAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'captain' => ['id' => $this->id, 'name' => $this->name, 'mobile' => $this->mobile],
            'is_active' => $this->is_active,
        ] + app(BalanceService::class)->account($this->resource);
    }
}
