<?php

namespace App\Services\Units;

/** What a device said about its units just now. No units at all means it isn't a pair or stack (any more). */
final readonly class UnitReading
{
    /**
     * @param  'ha'|'chassis'  $kind
     * @param  list<UnitRow>  $units
     * @param  string|null  $active  key of the active unit, null when the device didn't say
     */
    public function __construct(
        public string $kind,
        public ?string $mode = null,
        public array $units = [],
        public ?string $active = null,
    ) {}
}
