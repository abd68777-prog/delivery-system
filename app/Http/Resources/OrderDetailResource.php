<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Enums\OrderTransition;
use App\Enums\Permission;
use App\Models\Captain;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderStateMachine;
use Illuminate\Http\Request;

/**
 * An order with everything the order screen needs (openapi: OrderDetail):
 * the full text, the status history, the allowed actions for this user, and
 * the office share for the admin only. Load "captain", "cancelReason",
 * "createdBy" and "prints.user" before.
 *
 * @mixin Order
 */
class OrderDetailResource extends OrderListItemResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        return parent::toArray($request) + [
            'body' => $this->body,
            'notes' => $this->notes,
            'address_id' => $this->address_id,
            'area' => $this->area === null ? null : ['id' => $this->area->id, 'name' => $this->area->name],
            'office_share' => $this->when($user?->hasPermission(Permission::AccountingManage) === true, $this->office_share),
            'share_percent' => $this->when($user?->hasPermission(Permission::AccountingManage) === true, $this->share_percent),
            'is_locked' => $this->resource->isLocked(),
            'locked_by_payment_id' => $this->locked_by_payment_id,
            'cancel_reason' => $this->cancelReason === null ? null : new CancelReasonResource($this->cancelReason),
            'cancel_note' => $this->cancel_note,
            // orders.created_by is NOT NULL with a foreign key: always a user.
            'created_by' => ['id' => $this->createdBy->id, 'name' => $this->createdBy->name],
            'status_history' => $this->statusHistory(),
            'prints' => InvoicePrintResource::collection($this->prints),
            'actions' => $this->actions($user),
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function statusHistory(): array
    {
        $history = app(OrderStateMachine::class)->history($this->resource);

        $captains = Captain::query()->whereIn('id', $history->pluck('captain_id')->filter()->unique())->get()->keyBy('id');
        $users = User::query()->whereIn('id', $history->pluck('user_id')->unique())->get()->keyBy('id');

        return $history->map(function (array $item) use ($captains, $users) {
            $captain = $item['captain_id'] === null ? null : $captains->get($item['captain_id']);
            // activity_logs.user_id is a foreign key to users, which are never deleted.
            $user = $users[$item['user_id']];

            return [
                'event' => $item['event'],
                'from_status' => $item['from_status'],
                'to_status' => $item['to_status'],
                'captain' => $captain === null ? null : ['id' => $captain->id, 'name' => $captain->name, 'mobile' => $captain->mobile],
                'user' => ['id' => $user->id, 'name' => $user->name],
                'at' => $item['at'],
            ];
        })->values()->all();
    }

    /**
     * The buttons this user may use now (openapi: OrderActions).
     *
     * @return array<string, bool>
     */
    private function actions(?User $user): array
    {
        $order = $this->resource;
        $transitions = $user === null ? [] : app(OrderStateMachine::class)->available($order, $user);
        $can = fn (Permission $permission) => $user?->hasPermission($permission) === true;
        $editable = ! $order->status->isFinal();
        $withCaptain = $order->status === OrderStatus::CaptainWith && $order->captain_id !== null;
        $print = $can(Permission::InvoicesPrint) && $withCaptain;

        return [
            'assign' => in_array(OrderTransition::Assign, $transitions, true),
            'reassign' => in_array(OrderTransition::Reassign, $transitions, true),
            'unassign' => in_array(OrderTransition::Unassign, $transitions, true),
            'deliver' => in_array(OrderTransition::Deliver, $transitions, true),
            'edit' => $can(Permission::OrdersManage) && $editable,
            'edit_fee' => $can(Permission::OrdersEditFee) && $editable && ! $order->isLocked(),
            'edit_share' => $can(Permission::OrdersEditShare) && $order->status !== OrderStatus::Cancelled && ! $order->isLocked(),
            'print' => $print,
            'download_pdf' => $print,
            'whatsapp_captain' => $print,
            'cancel' => in_array(OrderTransition::Cancel, $transitions, true),
            'reopen' => in_array(OrderTransition::Reopen, $transitions, true),
        ];
    }
}
