<?php

namespace App\Enums;

/**
 * User roles.
 *
 * TODO: add the remaining roles from openapi.yaml once it is ready.
 */
enum UserRole: string
{
    case Manager = 'manager';
}
