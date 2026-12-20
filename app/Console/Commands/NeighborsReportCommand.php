<?php

namespace App\Console\Commands;

use App\Actions\Links\ReadNeighbors;
use App\Actions\Links\RecordNeighbors;
use App\Enums\DeviceStatus;
use App\Enums\PollMethod;
use App\Models\Device;
use App\Services\Neighbors\NeighborTables;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every device whose neighbours are read (LLDP / CDP / RouterOS neighbours, the MAC table and the
 * ARP cache: #85, #106, #121) and how that's going: polled over SNMP or the RouterOS API, by this
 * server or an agent. One row per device with a state, then a summary with the errors grouped.
 *
 * States, first match wins: `down` (ping-down), `failing` (the last read left an error),
 * `never` (no clean read yet), `stale` (the last clean read is older than two discovery passes),
 * `ok`. A clean read is one where LLDP and CDP were both read in full (neighbors_read_at).
 *
 * --device shows one device in full; with --read-now it reads it now instead of waiting for the
 * loop, and only shows the result unless --save records it as the loop would.
 */
class NeighborsReportCommand extends Command
{
    public const STATES = ['failing', 'never', 'stale', 'down', 'ok'];

    protected $signature = 'mymate:neighbors:report
        {--state= : Only these states, comma separated: failing,never,stale,down,ok}
        {--method= : Only these poll methods, comma separated: snmp,routeros}
        {--device= : One device in full: an id, a management IP or a name}
        {--read-now : With --device: read its neighbours now and show the result}
        {--save : With --read-now: also record the result, as the loop would}
        {--stale-after= : Minutes before a clean read counts as stale (default: two discovery passes)}
        {--json : Print JSON instead of tables}
        {--fail-on= : Exit 1 when any listed device is in one of these states, comma separated}';

    protected $description = 'List the devices whose neighbours are read, and how their reads are going';

    public function handle(ReadNeighbors $read, RecordNeighbors $record): int
    {
        $states = $this->listOption('state', self::STATES);
        $methods = $this->listOption('method', [PollMethod::Snmp->value, PollMethod::RouterOs->value]);
        $failOn = $this->listOption('fail-on', self::STATES);
        if ($states === false || $methods === false || $failOn === false) {
            return self::INVALID;
        }
        if (($this->option('read-now') || $this->option('save')) && ! $this->option('device')) {
            $this->error('--read-now and --save need --device.');

            return self::INVALID;
        }
        if ($this->option('save') && ! $this->option('read-now')) {
            $this->error('--save needs --read-now.');

            return self::INVALID;
        }
        $staleAfter = $this->option('stale-after') !== null
            ? (int) $this->option('stale-after')
            : (int) ceil(2 * max(60, (int) config('mymate.poll.discover_interval', 600)) / 60);
        if ($staleAfter < 1) {
            $this->error('--stale-after must be at least 1 minute.');

            return self::INVALID;
        }

        $query = $this->query($methods ?: [PollMethod::Snmp->value, PollMethod::RouterOs->value]);
        if ($needle = $this->option('device')) {
            $device = $this->findDevice($query, (string) $needle);
            if ($device === null) {
                return self::FAILURE;
            }

            return $this->showDevice($device, $staleAfter, $read, $record);
        }

        $rows = $query->get()->map(fn (Device $d) => $this->row($d, $staleAfter));
        if ($states) {
            $rows = $rows->filter(fn (array $r) => in_array($r['state'], $states, true))->values();
        }
        $rows = $rows->sortBy([
            fn (array $a, array $b) => array_search($a['state'], self::STATES, true) <=> array_search($b['state'], self::STATES, true),
            fn (array $a, array $b) => strcasecmp($a['name'], $b['name']),
        ])->values();

        $this->option('json') ? $this->printJson($rows, $staleAfter) : $this->printTables($rows, $staleAfter);

        if ($failOn && $rows->contains(fn (array $r) => in_array($r['state'], $failOn, true))) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @param  list<string>  $methods */
    private function query(array $methods): Builder
    {
        $current = fn ($q) => $q->from('neighbor_sightings')->whereColumn('neighbor_sightings.device_id', 'devices.id')
            ->whereColumn('neighbor_sightings.last_seen_at', '>=', 'devices.neighbors_read_at');

        return Device::query()
            ->whereIn('poll_method', $methods)
            ->select('devices.*')
            ->selectSub(fn ($q) => $current($q)->selectRaw('count(*)'), 'neighbors_current')
            ->selectSub(fn ($q) => $current($q)->whereNotNull('neighbor_sightings.remote_device_id')->selectRaw('count(*)'), 'neighbors_matched')
            ->selectSub(fn ($q) => $q->from('neighbor_sightings')->whereColumn('neighbor_sightings.device_id', 'devices.id')->selectRaw('count(*)'), 'neighbors_all')
            ->selectSub(fn ($q) => $q->from('fdb_entries')->whereColumn('fdb_entries.device_id', 'devices.id')->selectRaw('count(*)'), 'fdb_count')
            ->selectSub(fn ($q) => $q->from('arp_entries')->whereColumn('arp_entries.device_id', 'devices.id')->selectRaw('count(*)'), 'arp_count');
    }

    /** @return array<string, mixed> */
    private function row(Device $d, int $staleAfter): array
    {
        $readAt = $d->neighbors_read_at;
        $state = match (true) {
            $d->status === DeviceStatus::Down => 'down',
            $d->neighbor_error !== null => 'failing',
            $readAt === null => 'never',
            $readAt->lt(now()->subMinutes($staleAfter)) => 'stale',
            default => 'ok',
        };
        $current = (int) $d->neighbors_current;

        return [
            'id' => $d->id,
            'name' => $d->name,
            'mgmt_ip' => $d->mgmt_ip,
            'method' => ($d->agent_id !== null ? 'agent/' : '').$d->poll_method->value,
            'agent_id' => $d->agent_id,
            'ping' => $d->status->value,
            'polling' => $d->poll_error !== null ? 'failing' : 'ok',
            'poll_error' => $this->shorten($d->poll_error, $d),
            'last_read_at' => $readAt?->toIso8601String(),
            'last_read' => $readAt?->diffForHumans(short: true) ?? 'never',
            'state' => $state,
            'neighbors' => ['current' => $current, 'matched' => (int) $d->neighbors_matched, 'gone' => (int) $d->neighbors_all - $current],
            'fdb' => (int) $d->fdb_count,
            'arp' => (int) $d->arp_count,
            'error' => $this->shorten($d->neighbor_error, $d),
        ];
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    private function printTables(Collection $rows, int $staleAfter): void
    {
        if ($rows->isEmpty()) {
            $this->info('No devices match.');

            return;
        }
        $this->table(
            ['ID', 'Name', 'IP', 'Method', 'Ping', 'Polling', 'Last read', 'State', 'Nbrs (matched)', 'MAC', 'ARP', 'Error'],
            $rows->map(fn (array $r) => [
                $r['id'], $r['name'], $r['mgmt_ip'] ?? '-', $r['method'], $r['ping'], $r['polling'], $r['last_read'], $r['state'],
                "{$r['neighbors']['current']} ({$r['neighbors']['matched']})", $r['fdb'], $r['arp'],
                $r['error'] !== null ? mb_strimwidth($r['error'], 0, 70, '...') : '',
            ])->all(),
        );

        $this->newLine();
        $counts = $this->stateCounts($rows);
        $this->line(sprintf('%d device(s): ', $rows->count()).collect($counts)->map(fn (int $n, string $s) => "{$s} {$n}")->implode(', ')
            .". Stale after {$staleAfter} min.");

        $errors = $this->errorGroups($rows);
        if ($errors->isNotEmpty()) {
            $this->newLine();
            $this->table(['Devices', 'Error'], $errors->map(fn (int $n, string $e) => [$n, $e])->values()->all());
        }
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    private function printJson(Collection $rows, int $staleAfter): void
    {
        $this->line((string) json_encode([
            'generated_at' => now()->toIso8601String(),
            'stale_after_minutes' => $staleAfter,
            // An object even when empty: an empty PHP array would encode as [].
            'summary' => (object) $this->stateCounts($rows),
            'errors' => $this->errorGroups($rows)->map(fn (int $n, string $e) => ['error' => $e, 'devices' => $n])->values()->all(),
            'devices' => $rows->map(fn (array $r) => collect($r)->except('last_read')->all())->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function showDevice(Device $device, int $staleAfter, ReadNeighbors $read, RecordNeighbors $record): int
    {
        $r = $this->row($device, $staleAfter);
        $result = null;
        if ($this->option('read-now')) {
            if ($device->agent_id !== null) {
                $this->error("{$device->name} is polled by an agent, which reads its neighbours; it can't be read from here.");

                return self::FAILURE;
            }
            $started = microtime(true);
            $tables = $read($device);
            $result = $this->readResult($device, $tables, microtime(true) - $started);
            if ($this->option('save')) {
                $record($device, $tables);
                $device = $this->query([$device->poll_method->value])->whereKey($device->id)->firstOrFail();
                $r = $this->row($device, $staleAfter);
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(array_filter([
                'device' => $r,
                'errors' => $this->tableErrors($device->neighbor_error, $device),
                'read_now' => $result,
            ], fn ($v) => $v !== null), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['', ''], [
            ['Device', "{$r['name']} (#{$r['id']})"],
            ['Address', $r['mgmt_ip'] ?? '-'],
            ['Method', $r['method']],
            ['Ping', $r['ping']],
            ['Polling', $r['polling'].($r['poll_error'] ? " - {$r['poll_error']}" : '')],
            ['Last clean read', $r['last_read_at'] ? "{$r['last_read']} ({$r['last_read_at']})" : 'never'],
            ['State', $r['state']],
            ['Neighbours', "{$r['neighbors']['current']} now, {$r['neighbors']['matched']} matched to a device, {$r['neighbors']['gone']} gone"],
            ['MAC table', (string) $r['fdb']],
            ['ARP', (string) $r['arp']],
        ]);
        $errors = $this->tableErrors($device->neighbor_error, $device);
        if ($errors !== []) {
            $this->newLine();
            $this->line('Last read left these errors:');
            $this->table(['Table', 'Error'], collect($errors)->map(fn (string $e, string $t) => [$t, $e])->values()->all());
        }

        if ($result !== null) {
            $this->newLine();
            $this->line(sprintf('Read now, in %.1fs%s:', $result['seconds'], $this->option('save') ? ', and recorded' : ' (not recorded; --save to record it)'));
            $this->table(['Table', 'Result'], collect($result['tables'])->map(fn (string $v, string $t) => [$t, $v])->values()->all());
        }

        return self::SUCCESS;
    }

    /** @return array{seconds: float, tables: array<string, string>, neighbors: array<string, int>} */
    private function readResult(Device $device, NeighborTables $tables, float $seconds): array
    {
        $byProtocol = collect($tables->parse())->countBy(fn ($n) => $n->protocol)->all();
        $names = $device->poll_method === PollMethod::RouterOs ? ['neighbors', 'fdb', 'arp'] : ['lldp', 'cdp', 'fdb', 'arp'];
        $errors = collect($tables->errors)->map(fn (string $e) => $this->shorten($e, $device) ?? $e);
        $out = [];
        if ($errors->has('read')) {
            $out['read'] = (string) $errors->get('read');
        }
        foreach ($names as $t) {
            $out[$t] = $errors->get($t) ?? ($errors->has('read') ? 'not read' : 'ok, '.match ($t) {
                'fdb' => count($tables->fdb()).' entries',
                'arp' => count($tables->arp()).' entries',
                'neighbors' => array_sum($byProtocol).' neighbour(s)',
                default => ($byProtocol[$t] ?? 0).' neighbour(s)',
            });
        }

        return ['seconds' => round($seconds, 1), 'tables' => $out, 'neighbors' => $byProtocol];
    }

    /**
     * The device's own address taken out of an error, so the same failure on different devices
     * groups together and the line stays short ("SNMP walk failed: No response").
     */
    private function shorten(?string $error, Device $d): ?string
    {
        if ($error === null || $d->mgmt_ip === null) {
            return $error;
        }
        $ip = preg_quote((string) $d->mgmt_ip, '/');

        return trim((string) preg_replace(["/ (for|from|to) {$ip}(:\\d+)?/", "/{$ip}(:\\d+)?/"], ['', '<device>'], $error));
    }

    /** @return array<string, string> "lldp: ..; cdp: .." split per table */
    private function tableErrors(?string $error, Device $d): array
    {
        $out = [];
        foreach ($this->shorten($error, $d) !== null ? explode('; ', (string) $this->shorten($error, $d)) : [] as $part) {
            [$table, $why] = array_pad(explode(': ', $part, 2), 2, '');
            $out[$table] = $why;
        }

        return $out;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function stateCounts(Collection $rows): array
    {
        $counts = $rows->countBy('state');

        return collect(self::STATES)->mapWithKeys(fn (string $s) => [$s => (int) ($counts[$s] ?? 0)])->filter()->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<string, int>
     */
    private function errorGroups(Collection $rows): Collection
    {
        return $rows->pluck('error')->filter()->countBy()->sortDesc();
    }

    /** @return list<string>|false|null null when not given, false when it names something unknown */
    private function listOption(string $name, array $allowed): array|false|null
    {
        $value = $this->option($name);
        if ($value === null || $value === '') {
            return null;
        }
        $items = array_values(array_filter(array_map(fn ($s) => strtolower(trim($s)), explode(',', (string) $value))));
        $unknown = array_diff($items, $allowed);
        if ($unknown !== []) {
            $this->error("--{$name}: unknown ".implode(', ', $unknown).'. Use '.implode(', ', $allowed).'.');

            return false;
        }

        return $items;
    }

    /** An id, a management IP, an exact name (any case), else a unique partial name. */
    private function findDevice(Builder $query, string $needle): ?Device
    {
        $exact = (clone $query)->where(fn ($q) => $q
            ->when(ctype_digit($needle), fn ($q) => $q->orWhere('devices.id', (int) $needle))
            ->orWhere('devices.mgmt_ip', $needle)
            ->orWhereRaw('lower(devices.name) = ?', [mb_strtolower($needle)]))->get();
        $found = $exact->isNotEmpty() ? $exact : (clone $query)->whereRaw('lower(devices.name) like ?', ['%'.mb_strtolower(addcslashes($needle, '%_\\')).'%'])->get();

        if ($found->count() === 1) {
            return $found->first();
        }
        if ($found->isEmpty()) {
            $this->error("No device whose neighbours are read matches \"{$needle}\".");

            return null;
        }
        $this->error("\"{$needle}\" matches {$found->count()} devices; use an id:");
        $this->table(['ID', 'Name', 'IP'], $found->take(25)->map(fn (Device $d) => [$d->id, $d->name, $d->mgmt_ip ?? '-'])->all());

        return null;
    }
}
