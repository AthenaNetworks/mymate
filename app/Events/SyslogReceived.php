<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * New syslog has been stored (FR-41). Sent by the receiver at most every couple of seconds, and
 * carries ids only - never message text - so an open Syslog page knows to fetch what's new.
 *
 * Only on the shared `map` channel, which restricted operators can't join (they don't get the
 * Syslog page). Queued, not "now": the receiver's event loop must never wait on Reverb.
 */
class SyslogReceived implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public string $broadcastQueue = 'default';

    public function __construct(public int $latestId, public int $count) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('map');
    }

    public function broadcastAs(): string
    {
        return 'SyslogReceived';
    }

    /** @return array{latest_id:int, count:int} */
    public function broadcastWith(): array
    {
        return ['latest_id' => $this->latestId, 'count' => $this->count];
    }
}
