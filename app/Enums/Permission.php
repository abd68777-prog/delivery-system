<?php

namespace App\Enums;

/**
 * Permissions of the SRS §4.2 matrix (openapi.yaml: Permission).
 *
 * Each one is also a Gate, so routes and policies check the permission,
 * never the role: `->can(Permission::CaptainsManage->value)`.
 * Which role has which permission lives in UserRole::permissions().
 */
enum Permission: string
{
    /** Create and edit orders; assign, reassign and unassign a captain. */
    case OrdersManage = 'orders.manage';

    /** Mark an order delivered. */
    case OrdersDeliver = 'orders.deliver';

    /** Change the fee of an order. */
    case OrdersEditFee = 'orders.edit_fee';

    /** Change the office share of an order. */
    case OrdersEditShare = 'orders.edit_share';

    /** Cancel an order. */
    case OrdersCancel = 'orders.cancel';

    /** Reopen a delivered order. */
    case OrdersReopen = 'orders.reopen';

    /** Print, download the PDF and WhatsApp the captain. */
    case InvoicesPrint = 'invoices.print';

    /** Add and edit customers and their addresses. */
    case CustomersManage = 'customers.manage';

    /** Record captain absences and returns. */
    case AbsencesManage = 'absences.manage';

    /** Add, edit and deactivate captains. */
    case CaptainsManage = 'captains.manage';

    /** Accounting and payments; also every admin-only amount (e.g. a captain's balance). */
    case AccountingManage = 'accounting.manage';

    /** Reports and Excel export. */
    case ReportsView = 'reports.view';

    /** Settings. */
    case SettingsManage = 'settings.manage';

    /** Users. */
    case UsersManage = 'users.manage';

    /** The activity log. */
    case ActivityLogsView = 'activity_logs.view';
}
