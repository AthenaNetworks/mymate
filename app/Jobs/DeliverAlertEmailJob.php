<?php

namespace App\Jobs;

use App\Actions\Alerts\SendAlert;
use App\Models\AlertEvent;
use App\Models\AlertTransport;
use App\Support\EngineLog;
use App\Support\OutboundError;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Write and send one formatted alert: an email, or a Teams card. Queued, so drawing its graphs and a
 * slow server don't hold up checking the rest of the alerts, and retried when it can't be reached.
 * (Named for email, which came first: a new name would lose jobs queued across an upgrade.)
 */
class DeliverAlertEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 45;

    public function __construct(
        public int $transportId,
        public int $eventId,
        public bool $recovery,
    ) {
        $this->onQueue('poll'); // where alerts are evaluated; the workers there are quick
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 300];
    }

    public function handle(SendAlert $sender): void
    {
        $transport = AlertTransport::with('template')->find($this->transportId);
        $event = AlertEvent::with('policy')->find($this->eventId);
        if ($transport === null || ! $transport->enabled || $event?->policy === null) {
            return; // deleted or switched off since it was queued
        }
        if (! $this->recovery && $this->attempts() > 1 && $event->status === 'resolved') {
            return; // a late "down" after its recovery would only confuse
        }
        $sender->deliverFormatted($transport, $event->policy, $event, $this->recovery);
        if (! $this->recovery) {
            AlertEvent::whereKey($event->id)->update(['delivered' => true]);
        }
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('alert: formatted message gave up after retrying', [
            'transport_id' => $this->transportId,
            'error' => OutboundError::reason($e),
        ]);
    }
}
