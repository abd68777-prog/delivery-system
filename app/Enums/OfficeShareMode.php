<?php

namespace App\Enums;

/**
 * How a new order's office share is set (openapi: OfficeShareMode).
 */
enum OfficeShareMode: string
{
    /** The same amount on every order (default_office_share). */
    case Fixed = 'fixed';

    /** A percentage of the order's fee (office_share_percent). */
    case Percent = 'percent';
}
