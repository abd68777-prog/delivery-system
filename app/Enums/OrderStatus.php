<?php

namespace App\Enums;

/**
 * Order states (SRS §2.3, openapi: OrderStatus). Only OrderStateMachine
 * moves an order between them.
 */
enum OrderStatus: string
{
    /** Waiting for a captain. */
    case New = 'NEW';

    /** With a captain: the only state that counts as the captain's open order. */
    case CaptainWith = 'CAPTAIN_WITH';

    /** Final (only reopen, transition 08, leaves it). */
    case Delivered = 'DELIVERED';

    /** Final. */
    case Cancelled = 'CANCELLED';

    public function isFinal(): bool
    {
        return $this === self::Delivered || $this === self::Cancelled;
    }

    /** Arabic name from lang/ar/orders.php. */
    public function label(): string
    {
        return (string) __('orders.status.'.$this->value);
    }
}
