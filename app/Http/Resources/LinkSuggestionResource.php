<?php

namespace App\Http\Resources;

use App\Models\LinkSuggestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LinkSuggestion */
class LinkSuggestionResource extends JsonResource
{
    /**
     * The two ends in display order: the device whose shown name sorts first is on the left, so
     * every row for one device lines up whichever end discovery stored it as.
     *
     * @return array{0: array{0: mixed, 1: mixed}, 1: array{0: mixed, 1: mixed}}
     */
    public static function ends(LinkSuggestion $s): array
    {
        $a = [$s->aDevice, $s->aInterface];
        $b = [$s->bDevice, $s->bInterface];

        return self::compareEnds($a, $b) <= 0 ? [$a, $b] : [$b, $a];
    }

    /** Device name, then port, both natural and case-insensitive (ether2 before ether10). */
    public static function compareEnds(array $x, array $y): int
    {
        $name = fn (array $e) => (string) ($e[0]?->alias ?: $e[0]?->name);
        $port = fn (array $e) => (string) $e[1]?->name;

        return strnatcasecmp($name($x), $name($y)) ?: strnatcasecmp($port($x), $port($y));
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $end = fn ($device, $iface) => [
            'device_id' => $device?->id,
            'device_name' => $device?->alias ?: $device?->name,
            // Not shown; the Discovery page's search matches on it.
            'device_ip' => $device?->mgmt_ip,
            'interface_id' => $iface?->id,
            'interface_name' => $iface?->name,
        ];

        [[$aDev, $aIf], [$bDev, $bIf]] = self::ends($this->resource);

        return [
            'id' => $this->id,
            'a' => $end($aDev, $aIf),
            'b' => $end($bDev, $bIf),
            'protocol' => $this->protocol,
            'status' => $this->status,
            'first_seen_at' => $this->first_seen_at?->toIso8601String(),
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
