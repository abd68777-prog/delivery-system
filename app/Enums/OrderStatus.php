<?php

namespace App\Enums;

/**
 * Order states (SRS §2.3, openapi: OrderStatus).
 */
enum OrderStatus: string
{
    /** Waiting for a captain. */
    case New = 'NEW';

    /** With a captain: the only state that counts as the captain's open order. */
    case CaptainWith = 'CAPTAIN_WITH';

    /** Final. */
    case Delivered = 'DELIVERED';

    /** Final. */
    case Cancelled = 'CANCELLED';
}
