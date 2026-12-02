<?php

namespace App\Enums;

/**
 * A captain's status (SRS §3.3, openapi: CaptainStatus). Computed, never
 * stored, so it cannot disagree with the orders and absences.
 */
enum CaptainStatus: string
{
    /** Present, no open order. */
    case Available = 'available';

    /** Present, with open orders below the limit. */
    case Busy = 'busy';

    /** Present, at the limit (max_open_orders_per_captain). */
    case Full = 'full';

    /** Absent in the current work day. */
    case Absent = 'absent';

    /** Deactivated. */
    case Inactive = 'inactive';
}
