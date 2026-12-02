<?php

namespace App\Enums;

/**
 * Events written to the activity log (SRS §4.8; openapi.yaml: ActivityEvent).
 */
enum ActivityEvent: string
{
    case Created = 'created';
    case Updated = 'updated'; // any edit, including a setting or an account
    case Assigned = 'assigned';
    case Reassigned = 'reassigned';
    case Unassigned = 'unassigned';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Reopened = 'reopened';
    case ShareUpdated = 'share_updated';
    case Printed = 'printed';
    case PaymentCreated = 'payment_created';
    case PaymentCancelled = 'payment_cancelled';
    case Absent = 'absent';
    case Present = 'present';
    case Deactivated = 'deactivated';
    case Activated = 'activated';
}
