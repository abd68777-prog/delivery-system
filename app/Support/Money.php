<?php

namespace App\Support;

/**
 * Amounts (SRS §2.7): stored and entered in new Syrian pounds only, as whole
 * numbers. The old currency is shown next to a fee only to help (100 = 10,000 old).
 */
class Money
{
    /** The largest amount an unsigned int column holds. */
    public const MAX = 4294967295;

    /**
     * The equivalent in old Syrian pounds (× 100).
     */
    public static function oldCurrency(int $amount): int
    {
        return $amount * 100;
    }
}
