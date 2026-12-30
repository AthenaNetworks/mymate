<?php

namespace App\Actions\Topology;

use App\Models\Device;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Models\TopologyMark;
use App\Models\User;
use App\Services\Topology\TopologyCheck;
use Illuminate\Validation\ValidationException;

/**
 * Settles by hand what the topology check can't: confirms a record the network can't show, says where
 * a device is when nothing does, marks a difference as intended, or puts a finding aside. How long
 * that holds is up to TopologyCheck::mark().
 *
 * Confirming can change records too: the parent from the device's own link, or the place it's said to
 * be in. Those go through ChangeTopology, so they're listed under Changes and can be undone.
 *
 * @phpstan-type Place array{on: int, port?: ?int, own_port?: ?int, link?: bool}
 * @phpstan-type Item array{device: int, state: string, place?: ?Place}
 */
class SettleTopology
{
    /** The results each kind can be an answer to. */
    private const ANSWERS = [
        TopologyCheck::CONFIRMED => [TopologyCheck::UNVERIFIED],
        TopologyCheck::INTENDED => [TopologyCheck::WRONG, TopologyCheck::INCOMPLETE],
        TopologyCheck::DISMISSED => [TopologyCheck::WRONG, TopologyCheck::INCOMPLETE, TopologyCheck::UNVERIFIED],
    ];

    public function __construct(private readonly ChangeTopology $change) {}

    /**
     * What settling these would change in the records, without doing it.
     *
     * @param  list<Item>  $items
     * @return array{devices: list<array<string, mixed>>, skipped: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    public function preview(string $kind, array $items): array
    {
        return $this->change->describe(...$this->prepare($kind, $items));
    }

    /**
     * @param  list<Item>  $items
     * @return array{settled: list<int>, changed: list<int>, disputed: list<int>, skipped: list<array<string, mixed>>} the devices settled, the ids of the changes saved with them, and the devices the network shows elsewhere all the same
     */
    public function settle(string $kind, array $items, ?string $note, User $user): array
    {
        [$ids, $saved, $skipped] = $this->change->locked(function () use ($kind, $items, $note, $user) {
            [$rows, $skipped] = $this->prepare($kind, $items);
            [$saved, $refused] = $this->change->write(array_filter($rows, fn (array $r) => $r['changes'] !== []), $user);
            $rows = array_diff_key($rows, array_flip(array_column(array_column($refused, 'device'), 'id')));
            // As they are now that the changes are in: a fresh check, not the one the rows came from.
            foreach (app(CheckTopology::class)->snapshots(array_keys($rows)) as $id => $snapshot) {
                TopologyMark::query()->updateOrCreate(['device_id' => $id], [
                    'kind' => $kind, 'note' => $note, 'place' => $rows[$id]['said'] ?? null, 'snapshot' => $snapshot, 'user_id' => $user->id, 'marked_at' => now(),
                ]);
            }

            return [array_keys($rows), $saved, [...$skipped, ...$refused]];
        });
        $this->change->refreshLists($ids);
        $after = $saved === [] ? [] : app(CheckTopology::class)->forDevices(array_keys($saved))['devices'];

        return [
            'settled' => $ids,
            'changed' => array_values($saved),
            'disputed' => array_column(array_filter($after, fn (array $r) => $r['mark'] !== null && ! $r['mark']['stands']), 'id'),
            'skipped' => $skipped,
        ];
    }

    /**
     * Take the marks off again. What was changed along with them stays; that's undone from Changes.
     *
     * @param  list<int>  $devices
     * @return list<int> the devices that had one
     */
    public function reopen(array $devices): array
    {
        $ids = $this->change->locked(function () use ($devices) {
            $ids = TopologyMark::query()->whereIn('device_id', $devices)->pluck('device_id')->all();
            TopologyMark::query()->whereIn('device_id', $ids)->delete();

            return $ids;
        });
        $this->change->refreshLists($ids);

        return $ids;
    }

    /**
     * The devices that can be settled this way, with the changes that takes.
     *
     * @param  list<Item>  $items
     * @return array{0: array<int, array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<int, ?int>}
     */
    private function prepare(string $kind, array $items): array
    {
        $items = array_column($items, null, 'device');
        $found = array_column(app(CheckTopology::class)->forDevices(array_keys($items))['devices'], null, 'id');
        $rows = $skipped = [];
        foreach ($items as $id => $item) {
            $r = $found[$id] ?? null;
            if ($r === null) {
                continue; // deleted since
            }
            if (! hash_equals($r['state'], $item['state']) || ! in_array($r['result'], self::ANSWERS[$kind], true)) {
                $skipped[] = ChangeTopology::skip($r, ChangeTopology::CHANGED);

                continue;
            }
            $r['changes'] = [];
            if (isset($item['place'])) {
                [$r['changes'], $r['said']] = $this->place($r, $item['place']);
            } elseif ($kind === TopologyCheck::CONFIRMED) {
                $links = array_filter($r['recorded']['links'], fn (array $l) => $l['device'] !== null);
                $far = array_values(array_column(array_column($links, 'device'), null, 'id'));
                if ($r['recorded']['parent'] === null) {
                    if (count($far) !== 1) {
                        $skipped[] = ChangeTopology::skip($r, $far === [] ? 'Nothing is recorded for it, so say where it is instead.' : 'It has no parent and links to several devices, so say which one it is on instead.');

                        continue;
                    }
                    $r['changes'] = [self::parentChange(null, $far[0])];
                }
            }
            $rows[$id] = $r;
        }

        return $this->change->withoutLoops($rows, $skipped);
    }

    /**
     * What puts a device where it's said to be: its parent, and its link when that's asked for. A link
     * it already has is corrected, so its place and look on maps stay.
     *
     * @param  array<string, mixed>  $r
     * @param  Place  $place
     * @return array{0: list<array<string, mixed>>, 1: array{device: array<string, mixed>, port: ?string, own_port: ?string}} the changes, and the place in words
     */
    private function place(array $r, array $place): array
    {
        $on = Device::query()->find($place['on']);
        if ($on === null || $on->id === $r['id']) {
            throw ValidationException::withMessages(['items' => 'Pick another device for it to be on.']);
        }
        $to = ChangeTopology::ref($on);
        $port = $this->port($place['port'] ?? null, $on->id);
        $own = $this->port($place['own_port'] ?? null, $r['id']);
        $changes = [];
        $was = $r['recorded']['parent'];
        if (($was['id'] ?? null) !== $on->id) {
            $changes[] = self::parentChange($was, $to);
        }
        if ($place['link'] ?? false) {
            $links = array_values(array_filter($r['recorded']['links'], fn (array $l) => ! $l['extra'] && $l['device'] !== null));
            $has = array_find($links, fn (array $l) => $l['device']['id'] === $on->id) ?? $links[0] ?? null;
            $link = $has !== null ? Link::query()->with(['aInterface', 'bInterface'])->find($has['id']) : null;
            if ($link === null) {
                $changes[] = ['key' => "add:{$on->id}", 'kind' => 'link_add', 'link_id' => null, 'before' => null, 'after' => self::end($to, $port, $own)];
            } else {
                $isA = $link->a_device_id === $r['id'];
                [$farPort, $ownPort] = $isA ? [$link->bInterface, $link->aInterface] : [$link->aInterface, $link->bInterface];
                $before = self::end($has['device'], $farPort, $ownPort);
                // A port that isn't given stays as it is, unless the link moves to another device.
                $after = self::end($to, $port ?? ($has['device']['id'] === $on->id ? $farPort : null), $own ?? $ownPort);
                if ([$before['device']['id'], $before['port_id'], $before['own_port_id']] !== [$after['device']['id'], $after['port_id'], $after['own_port_id']]) {
                    $changes[] = ['key' => "link:{$link->id}", 'kind' => 'link_set', 'link_id' => $link->id, 'before' => $before, 'after' => $after];
                }
            }
        }

        return [$changes, ['device' => $to, 'port' => $port?->name, 'own_port' => $own?->name]];
    }

    private function port(?int $id, int $device): ?NetworkInterface
    {
        if ($id === null) {
            return null;
        }

        return NetworkInterface::query()->where('device_id', $device)->find($id)
            ?? throw ValidationException::withMessages(['items' => 'That port is on another device, or is gone.']);
    }

    /**
     * @param  ?array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return array<string, mixed>
     */
    private static function parentChange(?array $from, array $to): array
    {
        return ['key' => 'parent', 'kind' => 'parent', 'link_id' => null, 'before' => $from !== null ? ['device' => $from] : null, 'after' => ['device' => $to]];
    }

    /**
     * @param  array<string, mixed>  $device
     * @return array{device: array<string, mixed>, port: ?string, port_id: ?int, own_port: ?string, own_port_id: ?int}
     */
    private static function end(array $device, ?NetworkInterface $port, ?NetworkInterface $own): array
    {
        $name = fn (?NetworkInterface $p) => $p === null || TopologyCheck::isPlaceholder($p) ? null : $p->name;

        return ['device' => $device, 'port' => $name($port), 'port_id' => $port?->id, 'own_port' => $name($own), 'own_port_id' => $own?->id];
    }
}
