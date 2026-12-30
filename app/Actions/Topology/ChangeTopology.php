<?php

namespace App\Actions\Topology;

use App\Actions\Devices\UpdateDevice;
use App\Actions\Links\CreateLink;
use App\Actions\Links\DeleteLink;
use App\Actions\Links\RecordNeighbors;
use App\Actions\Links\UpdateLink;
use App\Exceptions\TopologyChangeRefused;
use App\Http\Controllers\Api\TopologyController;
use App\Models\Device;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Models\NetworkInterface;
use App\Models\TopologyChange;
use App\Models\User;
use App\Rules\NotADeviceDescendant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Accepts what the topology check found: corrects links, adds missing ones, removes extra ones and
 * sets parents, and can put it all back.
 *
 * The check is run again before anything is saved, and a device whose findings or records aren't
 * what the operator looked at is skipped, not guessed at. A device is changed as a whole or not at
 * all; one that's skipped doesn't hold up the others.
 *
 * @phpstan-type Item array{device: int, token: string, keys?: list<string>, host?: ?int}
 */
class ChangeTopology
{
    /** So two operators can't accept or undo at the same moment. Any number does, if nothing else uses it. */
    private const LOCK = 7_402_661;

    public const CHANGED = 'What is recorded or found has changed since you looked. Check it again.';

    /** A link's ends: what has to be as it was left for a change to be undone. */
    private const ENDS = ['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id'];

    public function __construct(
        private readonly UpdateDevice $updateDevice,
        private readonly CreateLink $createLink,
        private readonly UpdateLink $updateLink,
        private readonly DeleteLink $deleteLink,
        private readonly RecordNeighbors $neighbors,
    ) {}

    /**
     * What accepting would do, without doing it.
     *
     * @param  list<Item>  $items
     * @return array{devices: list<array<string, mixed>>, skipped: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    public function preview(array $items): array
    {
        return $this->describe(...$this->prepare($items));
    }

    /**
     * What saving these would do: each device's changes, and whose alerts they hold back.
     *
     * @param  array<int, array<string, mixed>>  $rows  as withoutLoops() gives them
     * @param  list<array<string, mixed>>  $skipped
     * @param  array<int, ?int>  $parents
     * @return array{devices: list<array<string, mixed>>, skipped: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    public function describe(array $rows, array $skipped, array $parents): array
    {
        return [
            'devices' => array_map(fn (array $r) => ['id' => $r['id'], 'name' => $r['name'], 'device_type' => $r['device_type'], 'mgmt_ip' => $r['mgmt_ip'], 'changes' => $r['changes']], array_values($rows)),
            'skipped' => $skipped,
            'alerts' => $this->alerts($rows, $parents),
        ];
    }

    /**
     * @param  list<Item>  $items
     * @return array{changed: list<int>, skipped: list<array<string, mixed>>} the ids of the saved changes, to undo them with
     */
    public function accept(array $items, User $user): array
    {
        [$saved, $skipped] = $this->locked(function () use ($items, $user) {
            [$rows, $skipped] = $this->prepare($items);
            [$saved, $refused] = $this->write($rows, $user);

            return [$saved, [...$skipped, ...$refused]];
        });
        $this->refreshLists(array_keys($saved));

        return ['changed' => array_values($saved), 'skipped' => $skipped];
    }

    /**
     * Run something in a transaction that no other accept, undo or settling can run beside.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public function locked(callable $do): mixed
    {
        return DB::transaction(function () use ($do) {
            DB::select('select pg_advisory_xact_lock(?)', [self::LOCK]);

            return $do();
        });
    }

    /**
     * Save each device's changes as one batch. Only inside locked().
     *
     * @param  array<int, array<string, mixed>>  $rows  as withoutLoops() gives them
     * @return array{0: array<int, int>, 1: list<array<string, mixed>>} device => its saved change, and the ones refused
     */
    public function write(array $rows, User $user): array
    {
        $batch = (string) Str::uuid();
        $saved = $refused = [];
        foreach ($rows as $r) {
            try {
                $saved[$r['id']] = DB::transaction(fn () => TopologyChange::create([
                    'batch' => $batch, 'device_id' => $r['id'], 'user_id' => $user->id,
                    'changes' => array_map(fn (array $c) => $this->save($r['id'], $c), $r['changes']),
                ]))->id;
            } catch (TopologyChangeRefused $e) {
                $refused[] = self::skip($r, $e->getMessage());
            }
        }
        $this->refuseLoops(array_keys($saved));

        return [$saved, $refused];
    }

    /**
     * Put back what was recorded before. Refused for a device that something else has changed since.
     *
     * @param  list<int>  $ids  the changes to undo
     * @return array{undone: list<int>, skipped: list<array<string, mixed>>}
     */
    public function undo(array $ids, User $user): array
    {
        [$undone, $skipped, $devices] = $this->locked(function () use ($ids, $user) {
            // The newest first, so several changes to one device come off in order.
            $rows = TopologyChange::query()->with('device')->whereIn('id', $ids)->whereNull('undone_at')->orderByDesc('id')->get();
            [$undone, $skipped, $devices] = [[], [], []];
            // Setting parents back one at a time can pass through a loop that isn't there at the end.
            $parents = $this->parents();
            foreach ($rows as $row) {
                foreach ($row->changes as $c) {
                    if ($c['kind'] === 'parent' && ($parents[$row->device_id] ?? null) === $c['now']) {
                        $parents[$row->device_id] = $c['was'];
                    }
                }
            }
            foreach ($rows as $row) {
                try {
                    DB::transaction(function () use ($row, $user, $parents) {
                        foreach (array_reverse($row->changes) as $c) {
                            $this->restore($row->device_id, $c, $parents);
                        }
                        $row->update(['undone_at' => now(), 'undone_by' => $user->id]);
                    });
                    $undone[] = $row->id;
                    $devices[] = $row->device_id;
                } catch (TopologyChangeRefused $e) {
                    $skipped[] = self::skip(self::ref($row->device), $e->getMessage());
                }
            }
            $this->refuseLoops($devices);

            return [$undone, $skipped, $devices];
        });
        $this->refreshLists($devices);

        return ['undone' => $undone, 'skipped' => $skipped];
    }

    /**
     * Why each change can't be undone, for the ones that can't.
     *
     * @param  Collection<int, TopologyChange>  $rows
     * @return array<int, string> change => the reason
     */
    public function blocked(Collection $rows): array
    {
        $all = $rows->whereNull('undone_at');
        $links = Link::withoutGlobalScopes()->whereIn('id', $all->flatMap(fn (TopologyChange $r) => array_column($r->changes, 'link_id'))->filter()->unique())->get()->keyBy('id');
        $parents = $this->parents();
        $out = [];
        foreach ($all as $row) {
            foreach ($row->changes as $c) {
                if (! $this->isAsLeft($c, $c['kind'] === 'parent' ? ($parents[$row->device_id] ?? null) : $links->get($c['link_id']))) {
                    $out[$row->id] = "It has been changed since, so it can't be undone here.";
                }
            }
        }

        return $out;
    }

    // --- Working out what to do ------------------------------------------------------------

    /**
     * The changes that still stand, by device.
     *
     * @param  list<Item>  $items
     * @return array{0: array<int, array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<int, ?int>} the devices to change, the skipped ones, and every device's parent afterwards
     */
    private function prepare(array $items): array
    {
        $items = array_column($items, null, 'device');
        // A fresh one: it keeps what it has loaded, and this has to see what's there now.
        $found = array_column(app(CheckTopology::class)->forDevices(array_keys($items))['devices'], null, 'id');
        $hosts = Device::query()->whereIn('id', array_filter(array_column($items, 'host')))->get(['id', 'name', 'alias', 'device_type', 'mgmt_ip'])->keyBy('id');
        $rows = $skipped = [];
        foreach ($items as $id => $item) {
            $r = $found[$id] ?? null;
            if ($r === null) {
                continue; // deleted since
            }
            if ($r['token'] === null || ! hash_equals($r['token'], $item['token'])) {
                $skipped[] = self::skip($r, self::CHANGED);

                continue;
            }
            if (isset($item['host'])) {
                $host = $hosts->get($item['host']);
                if ($r['needs_host'] === null || $host === null || isset($items[$host->id])) {
                    $skipped[] = self::skip($r, $host !== null && isset($items[$host->id]) ? "{$r['name']} can't run on another of these virtual machines." : self::CHANGED);

                    continue;
                }
                $r['changes'] = [[
                    'key' => 'parent', 'kind' => 'parent', 'link_id' => null,
                    'before' => $r['recorded']['parent'] !== null ? ['device' => $r['recorded']['parent']] : null,
                    'after' => ['device' => self::ref($host)],
                ]];
            } else {
                $r['changes'] = array_values(array_filter($r['changes'], fn (array $c) => in_array($c['key'], $item['keys'] ?? array_column($r['changes'], 'key'), true)));
            }
            if ($r['changes'] !== []) {
                $rows[$id] = $r;
            }
        }

        return $this->withoutLoops($rows, $skipped);
    }

    /**
     * Leave out devices whose new parent would close a loop. Judged with every new parent in place,
     * since swapping two devices round is fine once both have moved.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $skipped
     * @return array{0: array<int, array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<int, ?int>}
     */
    public function withoutLoops(array $rows, array $skipped): array
    {
        $now = $parents = $this->parents();
        $set = [];
        foreach ($rows as $id => $r) {
            foreach ($r['changes'] as $c) {
                if ($c['kind'] === 'parent') {
                    $parents[$id] = $set[$id] = $c['after']['device']['id'];
                }
            }
        }
        do {
            $bad = array_find_key($set, fn (int $parent, int $id) => NotADeviceDescendant::closesLoop($parents, $id, $parent));
            if ($bad !== null) {
                $parents[$bad] = $now[$bad] ?? null;
                $to = array_find($rows[$bad]['changes'], fn (array $c) => $c['kind'] === 'parent')['after']['device']['name'];
                $skipped[] = self::skip($rows[$bad], "{$to} is recorded as being below it, so making it the parent would create a loop.");
                unset($set[$bad], $rows[$bad]);
            }
        } while ($bad !== null);

        return [$rows, $skipped, $parents];
    }

    /**
     * Whose down alerts the new parents hold back: a device-down policy that suppresses dependents
     * says nothing about a device while its parent is down.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, ?int>  $parents  afterwards
     * @return list<array{parent: array<string, mixed>, devices: list<array{id: int, name: string, behind: int, other_way: ?string}>}>
     */
    private function alerts(array $rows, array $parents): array
    {
        $children = [];
        foreach ($parents as $id => $p) {
            if ($p !== null) {
                $children[$p][] = $id;
            }
        }
        $behind = function (int $id) use ($children): int {
            $seen = [$id => true];
            for ($queue = [$id]; $queue !== [];) {
                foreach ($children[array_shift($queue)] ?? [] as $c) {
                    if (! isset($seen[$c])) {
                        $seen[$c] = true;
                        $queue[] = $c;
                    }
                }
            }

            return count($seen) - 1;
        };
        $out = [];
        foreach ($rows as $id => $r) {
            foreach ($r['changes'] as $c) {
                if ($c['kind'] === 'parent') {
                    $to = $c['after']['device'];
                    // On an MLAG pair the other switch still carries it when the parent is down.
                    $other = array_find($r['found']['legs'] ?? [], fn (array $l) => $l['device']['id'] !== $to['id']);
                    $out[$to['id']] ??= ['parent' => $to, 'devices' => []];
                    $out[$to['id']]['devices'][] = ['id' => $id, 'name' => $r['name'], 'behind' => $behind($id), 'other_way' => $other['device']['name'] ?? null];
                }
            }
        }

        return array_values($out);
    }

    /** @return array<int, ?int> device => its recorded parent, for the whole fleet */
    private function parents(): array
    {
        return Device::withoutGlobalScopes()->toBase()->pluck('parent_device_id', 'id')->map(fn ($p) => $p !== null ? (int) $p : null)->all();
    }

    /**
     * @param  array<string, mixed>  $device
     * @return array{device: array{id: int, name: string, device_type: string, mgmt_ip: ?string}, reason: string}
     */
    public static function skip(array $device, string $reason): array
    {
        return ['device' => ['id' => $device['id'], 'name' => $device['name'], 'device_type' => $device['device_type'], 'mgmt_ip' => $device['mgmt_ip']], 'reason' => $reason];
    }

    /** @return array{id: int, name: string, device_type: string, mgmt_ip: ?string} */
    public static function ref(Device $d): array
    {
        return ['id' => $d->id, 'name' => $d->alias ?: $d->name, 'device_type' => (string) $d->device_type?->value, 'mgmt_ip' => $d->mgmt_ip];
    }

    // --- Saving, and putting back ----------------------------------------------------------

    /**
     * Make one change, and note what to put back: `was` and `now` are the parent's id, or the link's row.
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed> the change with those
     */
    private function save(int $id, array $c): array
    {
        if ($c['kind'] === 'parent') {
            $d = Device::withoutGlobalScopes()->lockForUpdate()->findOrFail($id);
            $was = $d->parent_device_id;
            if ($was !== ($c['before']['device']['id'] ?? null)) {
                throw new TopologyChangeRefused(self::CHANGED);
            }
            ($this->updateDevice)($d, ['parent_device_id' => $c['after']['device']['id']]);

            return $c + ['was' => $was, 'now' => $c['after']['device']['id']];
        }
        if ($c['kind'] === 'link_add') {
            $ends = ['a_device_id' => $id, 'a_interface_id' => $c['after']['own_port_id'], 'b_device_id' => $c['after']['device']['id'], 'b_interface_id' => $c['after']['port_id']];
            $this->refuseDuplicate($ends);
            $link = ($this->createLink)($ends);
            $this->dropSuggestions($ends);
            $c['link_id'] = $link->id;

            return $c + ['was' => null, 'now' => $ends];
        }

        $link = Link::withoutGlobalScopes()->lockForUpdate()->find($c['link_id']);
        $ends = fn (array $end, bool $deviceIsA) => $deviceIsA
            ? ['a_device_id' => $id, 'a_interface_id' => $end['own_port_id'], 'b_device_id' => $end['device']['id'], 'b_interface_id' => $end['port_id']]
            : ['a_device_id' => $end['device']['id'], 'a_interface_id' => $end['port_id'], 'b_device_id' => $id, 'b_interface_id' => $end['own_port_id']];
        $isA = $link?->a_device_id === $id;
        if ($link === null || $link->only(self::ENDS) !== $ends($c['before'], $isA)) {
            throw new TopologyChangeRefused(self::CHANGED);
        }
        if ($c['kind'] === 'link_remove') {
            $was = $link->getAttributes() + ['positions' => DB::table('map_link_positions')->where('link_id', $link->id)->get(['map_id', 'x', 'y'])->all()];
            ($this->deleteLink)($link);

            return $c + ['was' => $was, 'now' => null];
        }
        $was = $link->only(self::ENDS);
        $now = $ends($c['after'], $isA);
        $this->refuseDuplicate($now, $link->id);
        ($this->updateLink)($link, $now);
        $this->dropSuggestions($now);

        return $c + ['was' => $was, 'now' => $now];
    }

    /**
     * @param  array<string, mixed>  $c
     * @param  array<int, ?int>  $parents  every device's parent once the undo is done
     */
    private function restore(int $id, array $c, array $parents): void
    {
        $current = $c['kind'] === 'parent'
            ? Device::withoutGlobalScopes()->lockForUpdate()->findOrFail($id)
            : Link::withoutGlobalScopes()->lockForUpdate()->find($c['link_id']);
        if (! $this->isAsLeft($c, $c['kind'] === 'parent' ? $current->parent_device_id : $current)) {
            throw new TopologyChangeRefused("It has been changed since, so it can't be undone here.");
        }
        if ($c['kind'] === 'parent') {
            if ($c['was'] !== null && ! array_key_exists($c['was'], $parents)) {
                throw new TopologyChangeRefused("Its old parent, {$c['before']['device']['name']}, has been deleted.");
            }
            if ($c['was'] !== null && NotADeviceDescendant::closesLoop($parents, $id, $c['was'])) {
                throw new TopologyChangeRefused("{$c['before']['device']['name']} is below it now, so making it the parent again would create a loop.");
            }
            ($this->updateDevice)($current, ['parent_device_id' => $c['was']]);

            return;
        }
        if ($c['kind'] === 'link_add') {
            ($this->deleteLink)($current);

            return;
        }
        $ends = array_intersect_key($c['was'], array_flip(self::ENDS));
        foreach (['a', 'b'] as $side) {
            if (! Device::withoutGlobalScopes()->whereKey($ends["{$side}_device_id"])->exists()) {
                throw new TopologyChangeRefused("{$c['before']['device']['name']}, where the link went before, has been deleted.");
            }
            if ($ends["{$side}_interface_id"] !== null && ! NetworkInterface::query()->whereKey($ends["{$side}_interface_id"])->exists()) {
                throw new TopologyChangeRefused('A port the link was on before is gone.');
            }
        }
        $this->refuseDuplicate($ends, $c['link_id']);
        if ($c['kind'] === 'link_set') {
            ($this->updateLink)($current, $ends);

            return;
        }
        // The same id as before, so an older change to this link can still be undone.
        (new Link)->forceFill(array_diff_key($c['was'], ['positions' => 0]))->save();
        $maps = DB::table('maps')->whereIn('id', array_column($c['was']['positions'], 'map_id'))->pluck('id')->flip();
        foreach ($c['was']['positions'] as $p) {
            if (isset($maps[$p['map_id']])) {
                DB::table('map_link_positions')->insert($p + ['link_id' => $c['link_id'], 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /**
     * Whether what a change left behind is still there, untouched.
     *
     * @param  array<string, mixed>  $c
     * @param  Link|int|null  $current  the link, or the parent's id
     */
    private function isAsLeft(array $c, Link|int|null $current): bool
    {
        return match ($c['kind']) {
            'parent' => $current === $c['now'],
            'link_remove' => $current === null,
            // By value: jsonb doesn't keep the order of the keys.
            default => $current instanceof Link && $current->only(self::ENDS) == $c['now'],
        };
    }

    /** @param  array<string, ?int>  $ends */
    private function refuseDuplicate(array $ends, ?int $except = null): void
    {
        $flipped = ['a_device_id' => $ends['b_device_id'], 'a_interface_id' => $ends['b_interface_id'], 'b_device_id' => $ends['a_device_id'], 'b_interface_id' => $ends['a_interface_id']];
        // where() with an array turns a null into IS NULL.
        $exists = Link::withoutGlobalScopes()->when($except, fn ($q) => $q->whereKeyNot($except))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where($ends))->orWhere(fn ($q) => $q->where($flipped)))->exists();
        if ($exists) {
            throw new TopologyChangeRefused('There is already a link between those ports.');
        }
    }

    /**
     * Discovery's suggested links that a new or corrected one now accounts for.
     *
     * @param  array<string, ?int>  $ends
     */
    private function dropSuggestions(array $ends): void
    {
        [$a, $b] = [$ends['a_device_id'], $ends['b_device_id']];
        LinkSuggestion::query()->where(fn ($q) => $q->where(['a_device_id' => $a, 'b_device_id' => $b])->orWhere(fn ($q) => $q->where(['a_device_id' => $b, 'b_device_id' => $a])))->get()
            ->filter(fn (LinkSuggestion $s) => $this->neighbors->covered($s->a_device_id, $s->a_interface_id, $s->b_device_id, $s->b_interface_id))
            ->each->delete();
    }

    /**
     * The last word on loops. They're ruled out with every device's change in place, so if one was then
     * refused, what's left could still make one: save nothing.
     *
     * @param  list<int>  $ids
     */
    private function refuseLoops(array $ids): void
    {
        $parents = $this->parents();
        foreach ($ids as $id) {
            if (($parents[$id] ?? null) !== null && NotADeviceDescendant::closesLoop($parents, $id, $parents[$id])) {
                throw ValidationException::withMessages(['items' => 'Nothing was saved: some of these changed at the same moment, and the rest would put two devices below each other. Check again.']);
            }
        }
    }

    /**
     * The lists of sites and maps show the last scheduled check; bring the places touched up to date.
     *
     * @param  list<int>  $ids
     */
    public function refreshLists(array $ids): void
    {
        $was = Cache::get(TopologyController::CACHE_KEY);
        if ($ids !== [] && is_array($was)) {
            Cache::put(TopologyController::CACHE_KEY, app(CheckTopology::class)->resultsByDevice($ids) + $was, TopologyController::CACHE_SECONDS);
        }
    }
}
