<?php

namespace App\Jobs;

use App\Actions\Alerts\Messages\RecoveryProgress;
use App\Actions\Alerts\SendAlert;
use App\Models\AlertEvent;
use App\Models\AlertTransport;
use App\Support\EngineLog;
use App\Support\OutboundError;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Write and send one alert: a formatted email, a Teams card, or any Discord message. Queued, so drawing its graphs and a
 * slow server don't hold up checking the rest of the alerts, and retried when it can't be reached.
 * (Named for email, which came first: a new name would lose jobs queued across an upgrade.)
 */
class DeliverAlertEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 45;

    /** How often the service has said it's busy. (Not a constructor property: jobs queued before it existed have none.) */
    public int $waits = 0;

    /** For the recovery of a device that held others back: which of them it says are back. (Same reason.) */
    public ?RecoveryProgress $progress = null;

    private const MAX_WAITS = 30;

    public function __construct(
        public int $transportId,
        public int $eventId,
        public bool $recovery,
    ) {
        $this->onQueue('poll'); // where alerts are evaluated; the workers there are quick
    }

    public function saying(?RecoveryProgress $progress): self
    {
        $this->progress = $progress;

        return $this;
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
        if (! $this->recovery && ($this->attempts() > 1 || $this->waits > 0) && $event->status === 'resolved') {
            return; // a late "down" after its recovery would only confuse
        }
        try {
            $sender->deliverFormatted($transport, $event->policy, $event, $this->recovery, $this->progress);
        } catch (RequestException $e) {
            if (! $this->wait($e)) {
                throw $e;
            }

            return;
        }
        if (! $this->recovery) {
            ($transport->getsRecoveryUpdates() ? $event->together() : AlertEvent::whereKey($event->id))->update(['delivered' => true]);
        }
    }

    /**
     * Too many messages at once (a big outage): queue it again for when the service says. That isn't
     * a failed try, so an alert isn't lost for having many others in front of it.
     */
    private function wait(RequestException $e): bool
    {
        $after = $e->response->header('Retry-After');
        if ($e->response->status() !== 429 || ! is_numeric($after) || $this->waits >= self::MAX_WAITS) {
            return false;
        }
        $again = (new self($this->transportId, $this->eventId, $this->recovery))->saying($this->progress);
        $again->waits = $this->waits + 1;
        // Spread out, so that those waiting don't all come back at once.
        dispatch($again->delay(min(600, max(1, (int) ceil((float) $after))) + random_int(0, 2 + 2 * $this->waits)));

        return true;
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('alert: formatted message gave up after retrying', [
            'transport_id' => $this->transportId,
            'error' => OutboundError::reason($e),
        ]);
    }
}
