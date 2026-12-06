<?php

namespace App\Events;

use App\Models\User;
use App\Services\SettingsService;

/**
 * An order went into the waiting queue (new without a captain, or its
 * captain taken off): the only event that plays the sound (SRS §6 alert 01),
 * when the alert sound is on in the settings. "by" is who did it: their own
 * devices do not play the sound for their own action.
 */
class OrderQueued extends OfficeBroadcast
{
    public function __construct(
        public readonly int $orderId,
        public readonly ?int $byId,
    ) {}

    public function broadcastAs(): string
    {
        return 'order.queued';
    }

    /**
     * @return array{order: array<string, mixed>, play_sound: bool, by: array{id: int, name: string|null}|null}
     */
    public function broadcastWith(): array
    {
        $by = $this->byId === null ? null : User::query()->find($this->byId, ['id', 'name']);

        return [
            'order' => RealtimePayload::order(RealtimePayload::findOrder($this->orderId)),
            'play_sound' => app(SettingsService::class)->alertSoundEnabled(),
            'by' => $by === null ? null : ['id' => $by->id, 'name' => $by->name],
        ];
    }
}
