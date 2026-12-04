<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A realtime event on the office channel (openapi x-realtime, SRS §3.5).
 *
 * - Sent after the transaction commits, never for a change that was rolled
 *   back (ShouldDispatchAfterCommit).
 * - The event carries ids only: the payload is built by the queue worker on
 *   the "realtime" queue (the worker reads it first, and blocks on Redis
 *   instead of sleeping, so it leaves within milliseconds). The request
 *   never waits for Reverb, and a Reverb outage never fails a request.
 * - Built without a signed-in user, so admin fields (balance, office share)
 *   are never in the payload: one channel serves both roles.
 */
abstract class OfficeBroadcast implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public const QUEUE = 'realtime';

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('office')];
    }

    public function broadcastQueue(): string
    {
        return self::QUEUE;
    }

    abstract public function broadcastAs(): string;

    /**
     * @return array<string, mixed>
     */
    abstract public function broadcastWith(): array;
}
