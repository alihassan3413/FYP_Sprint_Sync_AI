<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final class TeamTimerChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly int $workspaceId,
        public readonly string $personPublicId,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("time.{$this->workspaceId}");
    }

    public function broadcastAs(): string
    {
        return 'timer.changed';
    }

    /**
     * @return array{person: string}
     */
    public function broadcastWith(): array
    {
        return ['person' => $this->personPublicId];
    }
}
