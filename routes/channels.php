<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Channels and events: x-realtime in docs/openapi.yaml. Authorized on
// POST /broadcasting/auth with the Clerk token (auth:clerk already refuses a
// deactivated account).

// The office: every active user, admin or staff. Payloads carry no admin field.
Broadcast::channel('office', fn (User $user) => $user->is_active);

// One user's own channel (user.deactivated signs out all their devices).
Broadcast::channel('user.{id}', fn (User $user, string $id) => (string) $user->id === $id);
