<?php

namespace App\Services\Trunks;

/** A device's trunks and their member ports, as one discovery read them. All ports are ifIndexes. */
final readonly class TrunkTable
{
    /**
     * @param  array<int, list<int>>  $members  trunk => its member ports (empty when none could be read)
     * @param  array<int, bool>  $complete  trunk => whether its list includes members that are down
     * @param  list<int>  $loose  ports the device positively reported as in no trunk
     * @param  array<int, int>|null  $mlagIds  trunk => its MLAG id; null when the source can't tell
     * @param  list<int>|null  $mlagPeerPorts  ports to the other switch of an MLAG pair; null when they couldn't be read
     */
    public function __construct(
        public array $members = [],
        public array $complete = [],
        public array $loose = [],
        public ?array $mlagIds = null,
        public ?array $mlagPeerPorts = null,
    ) {}
}
