<?php

namespace App\Http\Resources;

use App\Models\Captain;
use App\Services\BalanceService;
use Illuminate\Http\Request;

/**
 * The captain's account with the payment history, newest first (openapi:
 * CaptainAccountDetail). Load "payments" (see AccountingController) before.
 *
 * @mixin Captain
 */
class CaptainAccountDetailResource extends CaptainAccountResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $balance = app(BalanceService::class)->balance($this->resource);

        return parent::toArray($request) + [
            // The payment field starts with the whole balance (nothing when none is due).
            'suggested_payment' => max($balance, 0),
            'payments' => PaymentResource::collection($this->resource->payments),
        ];
    }
}
