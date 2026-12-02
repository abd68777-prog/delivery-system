<?php

namespace App\Enums;

/**
 * User roles (openapi.yaml: Role).
 */
enum UserRole: string
{
    /** The manager: all permissions (SRS 4.1). */
    case Admin = 'admin';

    /** The staff member: daily order work. */
    case Staff = 'staff';
}
