<?php

namespace App\Enums;

/**
 * What an activity log entry is about (openapi.yaml: EntityType).
 *
 * Each value is also the model's morph alias (AppServiceProvider), so a
 * model's getMorphClass() gives its entity type.
 */
enum EntityType: string
{
    case Order = 'order';
    case Customer = 'customer';
    case Address = 'address';
    case Captain = 'captain';
    case Absence = 'absence';
    case Payment = 'payment';
    case Settings = 'settings';
    case CancelReason = 'cancel_reason';
    case Area = 'area';
    case User = 'user';
}
