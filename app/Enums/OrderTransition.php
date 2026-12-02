<?php

namespace App\Enums;

/**
 * The only allowed order transitions (SRS §2.4, numbered 01-08), each with
 * the permission of whoever may perform it. OrderStateMachine refuses
 * anything else.
 */
enum OrderTransition: string
{
    /** 01: a new order without a captain goes to the waiting list. */
    case Create = 'create';

    /** 02: a new order given to a captain at once. */
    case CreateWithCaptain = 'create_with_captain';

    /** 03: a waiting order is given to a captain. */
    case Assign = 'assign';

    /** 04: another captain takes the order. */
    case Reassign = 'reassign';

    /** 05: the captain is taken off; the order waits again. */
    case Unassign = 'unassign';

    /** 06: delivered. */
    case Deliver = 'deliver';

    /** 07: cancelled (admin), from waiting or with a captain. */
    case Cancel = 'cancel';

    /** 08: a delivered order is reopened (admin), with the same captain. */
    case Reopen = 'reopen';

    /** SRS numbering. */
    public function number(): string
    {
        return match ($this) {
            self::Create => '01',
            self::CreateWithCaptain => '02',
            self::Assign => '03',
            self::Reassign => '04',
            self::Unassign => '05',
            self::Deliver => '06',
            self::Cancel => '07',
            self::Reopen => '08',
        };
    }

    /**
     * The states the order may be in. Empty for the two creating transitions
     * (the order does not exist yet).
     *
     * @return list<OrderStatus>
     */
    public function fromStatuses(): array
    {
        return match ($this) {
            self::Create, self::CreateWithCaptain => [],
            self::Assign => [OrderStatus::New],
            self::Reassign, self::Unassign, self::Deliver => [OrderStatus::CaptainWith],
            self::Cancel => [OrderStatus::New, OrderStatus::CaptainWith],
            self::Reopen => [OrderStatus::Delivered],
        };
    }

    public function to(): OrderStatus
    {
        return match ($this) {
            self::Create, self::Unassign => OrderStatus::New,
            self::CreateWithCaptain, self::Assign, self::Reassign, self::Reopen => OrderStatus::CaptainWith,
            self::Deliver => OrderStatus::Delivered,
            self::Cancel => OrderStatus::Cancelled,
        };
    }

    /** Who may do it (SRS §4.2). */
    public function permission(): Permission
    {
        return match ($this) {
            self::Create, self::CreateWithCaptain, self::Assign, self::Reassign, self::Unassign => Permission::OrdersManage,
            self::Deliver => Permission::OrdersDeliver,
            self::Cancel => Permission::OrdersCancel,
            self::Reopen => Permission::OrdersReopen,
        };
    }

    /** The activity log event, also the "status history" entry of the order. */
    public function event(): ActivityEvent
    {
        return match ($this) {
            self::Create, self::CreateWithCaptain => ActivityEvent::Created,
            self::Assign => ActivityEvent::Assigned,
            self::Reassign => ActivityEvent::Reassigned,
            self::Unassign => ActivityEvent::Unassigned,
            self::Deliver => ActivityEvent::Delivered,
            self::Cancel => ActivityEvent::Cancelled,
            self::Reopen => ActivityEvent::Reopened,
        };
    }

    public function createsOrder(): bool
    {
        return $this->fromStatuses() === [];
    }

    /**
     * Ends the order's time with its captain (the captain may become free).
     */
    public function releasesCaptain(): bool
    {
        return in_array($this, [self::Reassign, self::Unassign, self::Deliver, self::Cancel], true);
    }
}
