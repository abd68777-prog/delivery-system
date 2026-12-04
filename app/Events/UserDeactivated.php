<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The account was deactivated: every device of this user signs out at once
 * (SRS §4.3). The API already refuses the user's next request
 * (ACCOUNT_INACTIVE); this ends the open screens without waiting for one.
 */
class UserDeactivated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public function __construct(public readonly int $userId) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->userId}")];
    }

    public function broadcastQueue(): string
    {
        return OfficeBroadcast::QUEUE;
    }

    public function broadcastAs(): string
    {
        return 'user.deactivated';
    }

    /**
     * @return array{user_id: int}
     */
    public function broadcastWith(): array
    {
        return ['user_id' => $this->userId];
    }
}
