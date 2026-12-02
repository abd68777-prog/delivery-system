<?php

namespace App\Enums;

/**
 * User roles (openapi.yaml: Role).
 */
enum UserRole: string
{
    /** The manager: all permissions (SRS 4.1). There may be more than one. */
    case Admin = 'admin';

    /** The staff member: daily order work. */
    case Staff = 'staff';

    /**
     * The SRS §4.2 permission matrix, row by row.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Admin => Permission::cases(),
            self::Staff => [
                Permission::OrdersManage,     // create/edit orders, assign, reassign, unassign
                Permission::OrdersDeliver,    // delivered
                Permission::OrdersEditFee,    // edit the fee
                Permission::InvoicesPrint,    // print, PDF, WhatsApp the captain
                Permission::CustomersManage,  // customers and their addresses
                Permission::AbsencesManage,   // absences and returns
            ],
        };
    }

    public function can(Permission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }
}
