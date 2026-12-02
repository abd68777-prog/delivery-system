<?php

namespace App\Enums;

/**
 * User roles (openapi.yaml: Role).
 */
enum UserRole: string
{
    /** المدير */
    case Admin = 'admin';

    /** الموظف */
    case Staff = 'staff';
}
