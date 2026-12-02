<?php

namespace App\Exceptions;

use LogicException;

/**
 * Nobody may edit or delete the activity log, not even the admin (SRS §4.8).
 * A programming error, never shown to users.
 */
final class ActivityLogIsAppendOnly extends LogicException
{
    public static function forOperation(string $operation): self
    {
        return new self("The activity log is append only: {$operation} is not allowed.");
    }
}
