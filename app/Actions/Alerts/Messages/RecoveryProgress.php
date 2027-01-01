<?php

namespace App\Actions\Alerts\Messages;

/**
 * What one recovery message says about the devices behind the one that came back. Fixed when the
 * message is decided, since a queued one is written later, when more may have returned.
 */
final class RecoveryProgress
{
    /**
     * @param  list<int>  $counted  the devices still down as of the last message (or counted in the DOWN, for the first)
     * @param  list<int>  $back  those of them that are back
     * @param  list<int>  $separate  those of them that now have an alert of their own
     * @param  bool  $followUp  not the first message since the device itself came back
     * @param  bool  $updates  whether more messages follow while some are still down
     */
    public function __construct(
        public readonly array $counted,
        public readonly array $back,
        public readonly array $separate = [],
        public readonly bool $followUp = false,
        public readonly bool $updates = false,
    ) {}

    /** RESOLVED means the whole outage is over. Without updates nothing would follow an UPDATE, so it's always RESOLVED. */
    public function isUpdate(): bool
    {
        return $this->updates && count($this->back) < count($this->counted);
    }

    /**
     * Whether this speaks for every device of a shared STILL DOWN that `$id` was in, rather than for
     * that one alone. A follow-up always does: it only counts the devices that were still waited for.
     */
    public function shared(int $id): bool
    {
        return $this->followUp || in_array($id, $this->counted, true);
    }

    public function label(): string
    {
        return $this->isUpdate() ? 'UPDATE' : 'RESOLVED';
    }
}
