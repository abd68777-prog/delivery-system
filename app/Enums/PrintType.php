<?php

namespace App\Enums;

/**
 * How an invoice was given out (openapi: PrintType). Both count as a copy:
 * anything after the first one is a duplicate.
 */
enum PrintType: string
{
    /** Printed on the 80mm thermal printer. */
    case Print = 'print';

    /** Downloaded as a PDF in the browser (sent to the captain on WhatsApp). */
    case Pdf = 'pdf';
}
