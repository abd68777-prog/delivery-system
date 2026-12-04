<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Services\SettingsService;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * What the 80mm invoice prints (openapi: Invoice, SRS §2.6). The customer's
 * name, mobile and address come from the order's own copy, so editing the
 * customer later never changes an invoice. No prices for the items. Load
 * "captain" before.
 *
 * @mixin Order
 */
class InvoiceResource extends JsonResource
{
    /** One new Syrian pound = 100 old pounds. */
    private const OLD_CURRENCY_RATE = 100;

    public function __construct(Order $order, private readonly bool $isDuplicate)
    {
        parent::__construct($order);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $settings = app(SettingsService::class);
        // InvoiceService::ensurePrintable() refuses an order without a captain.
        $captain = $this->captain ?? throw new LogicException("Order {$this->id} has no captain to invoice.");

        return [
            'office' => [
                'name' => $settings->officeName(),
                'phone' => $settings->officePhone(),
                'logo_url' => $settings->officeLogoUrl(),
            ],
            'order_number' => $this->number,
            'created_at' => $this->created_at,
            'customer_name' => $this->customer_name,
            'customer_mobile' => $this->customer_mobile,
            'address_text' => $this->address_text,
            'body' => $this->body,
            'notes' => $this->notes,
            'fee' => $this->fee,
            'fee_old_currency' => $settings->invoiceShowOldCurrency() ? $this->fee * self::OLD_CURRENCY_RATE : null,
            'captain_name' => $captain->name,
            'is_duplicate' => $this->isDuplicate,
            'whatsapp_url' => PhoneNormalizer::whatsappUrl(
                $captain->mobile,
                (string) __('orders.whatsapp_text', ['number' => $this->number]),
            ),
        ];
    }
}
