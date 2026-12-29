<?php

namespace App\Services\Trunks;

use Carbon\CarbonInterface;

/** What is at the other end of one cable, as far as My Mate knows. */
final readonly class TrunkEnd
{
    /**
     * @param  int|null  $deviceId  the My Mate device there
     * @param  string|null  $heardAs  the name it gave itself, when that isn't how the device was recognised:
     *                                one unit of a firewall pair, say
     * @param  int|null  $portId  its port, when it's one My Mate has
     * @param  int|null  $trunkId  the trunk that port is in
     * @param  string|null  $trunkName  its name, which the device can report even when My Mate doesn't have it
     */
    public function __construct(
        public ?int $deviceId = null,
        public ?string $heardAs = null,
        public ?int $portId = null,
        public ?string $portName = null,
        public ?int $trunkId = null,
        public ?string $trunkName = null,
        public ?CarbonInterface $seenAt = null,
    ) {}
}
