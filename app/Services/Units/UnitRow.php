<?php

namespace App\Services\Units;

final readonly class UnitRow
{
    /**
     * @param  'active'|'standby'|'member'|null  $role
     * @param  'up'|'starting'|'down'|'missing'|'unknown'  $state
     * @param  array<int, array{name: string, up: bool, link: bool}>|null  $ports  by ifIndex; null when they couldn't be read
     */
    public function __construct(
        public string $key,
        public int $position,
        public string $name,
        public ?string $serial = null,
        public ?string $model = null,
        public ?string $role = null,
        public string $state = 'up',
        public ?bool $synced = null,
        public ?int $uptime = null,
        public ?array $ports = null,
    ) {}
}
