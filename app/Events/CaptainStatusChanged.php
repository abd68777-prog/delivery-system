<?php

namespace App\Events;

use App\Http\Resources\CaptainResource;
use App\Models\Captain;
use App\Services\CaptainStatusService;

/**
 * A captain's board card changed: assigned, freed, absent, present, added,
 * edited, deactivated or activated (openapi CaptainWithStatus, no balance).
 *
 * queue_position is this captain's place at the moment of the event. A
 * change to one captain moves the others behind them: the frontend orders
 * the available captains by waiting_since (the same order as the queue).
 */
class CaptainStatusChanged extends OfficeBroadcast
{
    public function __construct(public readonly int $captainId) {}

    public function broadcastAs(): string
    {
        return 'captain.status_changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $statuses = app(CaptainStatusService::class);
        $captain = Captain::query()->findOrFail($this->captainId);

        // The queue position needs the other active captains (a fixed
        // number of queries, like the board).
        $captain = $captain->is_active
            ? $statuses->inQueueOrder($statuses->withStatusData(Captain::query()->active())->get())
                ->firstWhere('id', $this->captainId) ?? $statuses->load($captain)
            : $statuses->load($captain);

        return (new CaptainResource($captain))->resolve(RealtimePayload::noUser());
    }
}
