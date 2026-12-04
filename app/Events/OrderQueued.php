<?php

namespace App\Events;

use App\Services\SettingsService;

/**
 * An order went into the waiting queue (new without a captain, or its
 * captain taken off): the only event that plays the sound (SRS §6 alert 01),
 * when the alert sound is on in the settings.
 */
class OrderQueued extends OfficeBroadcast
{
    public function __construct(public readonly int $orderId) {}

    public function broadcastAs(): string
    {
        return 'order.queued';
    }

    /**
     * @return array{order: array<string, mixed>, play_sound: bool}
     */
    public function broadcastWith(): array
    {
        return [
            'order' => RealtimePayload::order(RealtimePayload::findOrder($this->orderId)),
            'play_sound' => app(SettingsService::class)->alertSoundEnabled(),
        ];
    }
}
