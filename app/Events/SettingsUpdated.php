<?php

namespace App\Events;

use App\Http\Resources\PublicSettingsResource;
use App\Services\SettingsService;

/**
 * The operating settings changed (openapi PublicSettings). Limits and alert
 * times change the captains' statuses and the alerts: the frontend reloads
 * GET /dashboard.
 */
class SettingsUpdated extends OfficeBroadcast
{
    public function broadcastAs(): string
    {
        return 'settings.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return (new PublicSettingsResource(app(SettingsService::class)))->resolve(RealtimePayload::noUser());
    }
}
