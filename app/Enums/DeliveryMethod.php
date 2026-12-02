<?php

namespace App\Enums;

/**
 * How the invoice reaches the captain (openapi: DeliveryMethod).
 */
enum DeliveryMethod: string
{
    /** Printed and handed over (the default for an available captain). */
    case Print = 'print';

    /** Sent on WhatsApp (the default for a busy captain, who is out). */
    case Whatsapp = 'whatsapp';
}
