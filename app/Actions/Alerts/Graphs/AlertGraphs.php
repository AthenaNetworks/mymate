<?php

namespace App\Actions\Alerts\Graphs;

use App\Actions\Alerts\Messages\MarkdownSafe;
use App\Actions\History\HistoryTiers;
use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The graphs a message template asked for with `{% graph %}`: which device and port, which stretch
 * of time, the readings, and the picture. It only knows about the alert (its template context), not
 * about email, so another transport can use it too.
 *
 *  - latency: pings of the alert's device (for a link alert, its far end), as Smokeping draws them.
 *  - bandwidth: the port or link the alert is about, otherwise the link to the device's upstream,
 *    read from the upstream's port where it has one: a device that's down can't be polled. With no
 *    known upstream, the port labelled as its WAN; without that, no graph rather than a wrong one.
 *
 * It covers the run-up (60 minutes, 30 for a recovery, or the tag's window) and everything since.
 * After a long outage the run-up grows with it, so it can still be seen.
 */
class AlertGraphs
{
    public const NAMES = ['latency', 'bandwidth'];

    private const LABELS = ['latency' => 'Latency graph', 'bandwidth' => 'Traffic graph'];

    /** What {% graph %} leaves in a message body. */
    private const PLACEHOLDER = '/!\[(latency|bandwidth)\]\(graph:\1(?:\?window=(\d+))?\)/';

    /** The most graphs in one message. */
    private const MAX = 4;

    private const POINTS = 90;

    private const CAPACITY = '#6b7280';

    private const THRESHOLD = '#b91c1c';

    public function __construct(
        private SvgToPng $png,
        private HistoryTiers $tiers,
        private Settings $settings,
    ) {}

    /** Whether this server can draw pictures (otherwise messages link to the graphs). */
    public function available(): bool
    {
        return $this->png->available();
    }

    /** Take the graphs out, for a one-line message. */
    public static function strip(string $text): string
    {
        return (string) preg_replace(self::PLACEHOLDER, '', $text);
    }

    /**
     * The graphs a message body asks for, by placeholder. A graph with nothing to show (no
     * readings, no upstream link) is left out. `$small` draws them in few bytes, for a transport
     * with a tight limit.
     *
     * @param  array<string, mixed>  $context  the alert's template context
     * @return array<string, Graph>
     */
    public function in(string $markdown, array $context, bool $pictures, bool $small = false): array
    {
        preg_match_all(self::PLACEHOLDER, $markdown, $found, PREG_SET_ORDER);
        $out = [];
        foreach ($found as $m) {
            if (isset($out[$m[0]]) || count($out) >= self::MAX) {
                continue;
            }
            $graph = $this->graph($m[1], isset($m[2]) ? (int) $m[2] : null, $context, $pictures, $small);
            if ($graph !== null) {
                $out[$m[0]] = $graph;
            }
        }

        return $out;
    }

    /**
     * Put the graphs into the body with `$write` (Markdown for one graph), and drop the rest.
     *
     * @param  array<string, Graph>  $graphs
     * @param  callable(Graph): string  $write
     */
    public static function place(string $markdown, array $graphs, callable $write): string
    {
        return (string) preg_replace_callback(
            self::PLACEHOLDER, fn ($m) => isset($graphs[$m[0]]) ? $write($graphs[$m[0]]) : '', $markdown,
        );
    }

    /** A graph as a plain link. */
    public static function link(Graph $graph): string
    {
        return "[{$graph->label}]({$graph->url})";
    }

    /** @param array<string, mixed> $context */
    private function graph(string $name, ?int $window, array $context, bool $pictures, bool $small): ?Graph
    {
        // Several transports can send the same alert: draw it once.
        $event = (int) ($context['alert']['id'] ?? 0);
        $key = "alert-graph:{$event}:".($context['alert']['status'] ?? '').":{$name}:".($window ?? 'auto').($small ? ':small' : '');
        if ($event > 0 && $pictures && is_array($hit = Cache::get($key))) {
            return new Graph($name, self::LABELS[$name], $hit['url'], $hit['alt'], base64_decode($hit['png']));
        }

        $start = $context['alert']['started_at'] ?? null;
        if (! $start instanceof Carbon) {
            return null;
        }
        $end = $context['alert']['resolved_at'] ?? null;
        $end = $end instanceof Carbon ? $end->getTimestamp() : null;
        $start = $start->getTimestamp();
        $to = max($start + 60, now()->getTimestamp());
        $runUp = max(60 * ($window ?? ($end !== null ? 30 : 60)), intdiv(($end ?? $to) - $start, 4));
        // Raw readings only, and never more than a week of them.
        $from = max($start - $runUp, $to - 7 * 86400, $this->tiers->cutoff('raw')->getTimestamp());
        if ($from >= $to) {
            return null;
        }
        $step = $this->step($name, $to - $from, ($context['device']['id'] ?? null) === 0);
        if ($start > $from) {
            // A step begins where the alert does, so none mixes readings from before and after.
            $from = $start - (int) ceil(($start - $from) / $step) * $step;
        }

        $drawing = $name === 'latency' ? $this->latency($context, $from, $to, $step, $start) : $this->bandwidth($context, $from, $to, $step, $start);
        if ($drawing === null) {
            return null;
        }
        $png = $pictures ? $this->draw($drawing['svg'], $context, $from, $to, $start, $end, $small) : null;
        if ($png !== null && $event > 0) {
            Cache::put($key, ['url' => $drawing['url'], 'alt' => $drawing['alt'], 'png' => base64_encode($png)], 600);
        }

        return new Graph($name, self::LABELS[$name], $drawing['url'], $drawing['alt'], $png);
    }

    /**
     * @param  \Closure(ChartSvg): string  $svg
     * @param  array<string, mixed>  $context
     */
    private function draw(\Closure $svg, array $context, int $from, int $to, int $start, ?int $end, bool $small): ?string
    {
        if (! $this->png->available()) {
            return null;
        }
        // In a big outage the first emails get pictures and the rest links, so mail keeps moving.
        $draw = fn () => $this->png->{$small ? 'small' : '__invoke'}($svg(new ChartSvg(
            $from, $to, $start, $end, (string) $context['timezone'],
            (($context['alert']['kind'] ?? null) === 'device_down' ? 'down ' : 'since ').$context['alert']['started_at']->format('H:i'),
        )));
        if (($context['alert']['id'] ?? 0) === 0) {
            return $draw(); // a preview or a test
        }
        $limit = (int) config('mymate.alert_graphs.per_minute', 60);
        if ($limit <= 0) {
            return null;
        }
        $out = null;
        RateLimiter::attempt('alert-graphs', $limit, function () use ($draw, &$out): void {
            $out = $draw();
        });

        return $out;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{svg: \Closure(ChartSvg): string, url: string, alt: string}|null
     */
    private function latency(array $context, int $from, int $to, int $step, int $start): ?array
    {
        $id = $context['device']['id'] ?? null;
        if ($id === 0) {
            $steps = SampleSeries::latency($from, $to, $step, $start, $context['alert']['resolved_at']?->getTimestamp());
            $who = $context['device']['name'].' ('.$context['device']['ip'].')';
        } else {
            $device = $id !== null ? Device::find($id) : $this->linkOf($context)?->bDevice;
            if ($device === null) {
                return null;
            }
            $id = $device->id;
            $who = $device->name.($device->mgmt_ip ? " ({$device->mgmt_ip})" : '');
            $steps = $this->pings($id, $from, $to, $step);
        }
        $medians = array_filter(array_column($steps, 'p50'), fn ($v) => $v !== null);
        if ($medians === []) {
            return null;
        }

        $before = array_filter($steps, fn ($s) => $start >= $s['t'] + $step);
        $usual = self::median(array_filter(array_column($before ?: $steps, 'p50'), fn ($v) => $v !== null));
        $losses = array_filter(array_column($before ?: $steps, 'loss'), fn ($v) => $v !== null);
        $loss = $losses === [] ? 0 : (int) round(array_sum($losses) / count($losses));
        $alt = "Latency to {$who}: usually about ".ChartSvg::num($usual ?? self::median($medians)).' ms, up to '
            .ChartSvg::num(max($medians)).' ms'.($loss > 0 ? ", with {$loss}% packet loss before the alert" : '').'.';

        return [
            'svg' => fn (ChartSvg $c) => $c->latency("Latency · {$who}", $steps, $step),
            'url' => $this->url("/devices/{$id}?tab=graphs&from={$from}&to={$to}"),
            'alt' => $alt,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{svg: \Closure(ChartSvg): string, url: string, alt: string}|null
     */
    private function bandwidth(array $context, int $from, int $to, int $step, int $start): ?array
    {
        if (($context['device']['id'] ?? null) === 0) {
            $steps = SampleSeries::traffic($from, $to, $step, $start, $context['alert']['resolved_at']?->getTimestamp());
            $port = ['device' => 0, 'id' => 0, 'flip' => false, 'title' => 'Upstream link · gw-01 ether2', 'labels' => ['to device', 'from device'], 'mbps' => 1000];
        } else {
            $port = $this->port($context, $from, $to);
            if ($port === null) {
                return null;
            }
            $steps = $this->rates($port['id'], $from, $to, $step, $port['flip']);
        }
        $all = array_filter([...array_column($steps, 'in'), ...array_column($steps, 'out')], fn ($v) => $v !== null);
        if ($all === []) {
            return null;
        }

        $limits = [];
        $threshold = $context['policy']['threshold'] ?? null;
        $kind = $context['alert']['kind'] ?? null;
        if ($port['mbps']) {
            $limits[] = ['capacity', $port['mbps'] * 1e6, self::CAPACITY];
            if ($kind === 'high_util' && $threshold) {
                $limits[] = ['alert at', $port['mbps'] * 1e4 * $threshold, self::THRESHOLD];
            }
        }
        if ($kind === 'low_throughput' && $threshold) {
            $limits[] = ['alert below', $threshold * 1e6, self::THRESHOLD];
        }
        $peak = max($all);
        $alt = "{$port['title']}: traffic peaked at ".ChartSvg::bps($peak)
            .($port['mbps'] ? ' ('.round($peak / ($port['mbps'] * 1e4)).'% of its '.ChartSvg::bps($port['mbps'] * 1e6).' capacity)' : '').'.';

        return [
            'svg' => fn (ChartSvg $c) => $c->traffic($port['title'], $steps, $step, $port['labels'], $limits),
            'url' => $this->url("/devices/{$port['device']}/ports/{$port['id']}?from={$from}&to={$to}"),
            'alt' => $alt,
        ];
    }

    /**
     * The port to graph. `flip` swaps in and out, so the first series is what the first label says.
     *
     * @param  array<string, mixed>  $context
     * @return array{device:int, id:int, flip:bool, title:string, labels:array{0:string,1:string}, mbps:?int}|null
     */
    private function port(array $context, int $from, int $to): ?array
    {
        if ($link = $this->linkOf($context)) {
            $if = $link->aInterface ?? $link->bInterface;
            if ($if === null) {
                return null;
            }
            $isA = $if->id === $link->a_interface_id;

            return [
                'device' => $if->device_id, 'id' => $if->id, 'flip' => ! $isA,
                'title' => 'Link · '.$link->aDevice?->name.' to '.$link->bDevice?->name,
                'labels' => ['back', 'towards '.mb_strimwidth((string) $link->bDevice?->name, 0, 14, '…')],
                'mbps' => $link->effAbMbps(),
            ];
        }
        if ($id = $context['interface']['id'] ?? null) {
            $if = NetworkInterface::with('device')->find($id);

            return $if === null ? null : [
                'device' => $if->device_id, 'id' => $if->id, 'flip' => false,
                'title' => "Traffic · {$if->device?->name} {$if->name}", 'labels' => ['in', 'out'], 'mbps' => $if->speed_mbps ?: null,
            ];
        }

        $device = Device::find($context['device']['id'] ?? null);
        if ($device === null) {
            return null;
        }

        return $this->upstreamPort($device, $from, $to) ?? $this->wanPort($device, $from, $to);
    }

    /** @return array{device:int, id:int, flip:bool, title:string, labels:array{0:string,1:string}, mbps:?int}|null */
    private function upstreamPort(Device $device, int $from, int $to): ?array
    {
        $near = $far = [];
        foreach ($this->upstreamLinks($device) as $l) {
            [$own, $other] = $l->a_device_id === $device->id ? [$l->aInterface, $l->bInterface] : [$l->bInterface, $l->aInterface];
            if ($own !== null) {
                $near[$own->id] = [$own, $l];
            }
            if ($other !== null) {
                $far[$other->id] = [$other, $l];
            }
        }
        $id = $this->busiest(array_keys($far), $from, $to);
        $isFar = $id !== null;
        $id ??= $this->busiest(array_keys($near), $from, $to);
        if ($id === null) {
            return null;
        }
        [$if, $link] = $isFar ? $far[$id] : $near[$id];

        return [
            'device' => $if->device_id, 'id' => $if->id,
            'flip' => $isFar, // what the upstream sends out is what the device gets in
            'title' => ($device->device_type === DeviceType::Internet ? 'Link' : 'Upstream link')." · {$if->device?->name} {$if->name}",
            'labels' => ['to device', 'from device'], 'mbps' => $link->effAbMbps(),
        ];
    }

    /**
     * The links that lead up from a device: those to its parent, or to internet devices, or its
     * only link when that doesn't go to something behind it.
     *
     * @return list<Link>
     */
    private function upstreamLinks(Device $device): array
    {
        $links = Link::with(['aDevice', 'bDevice', 'aInterface.device', 'bInterface.device'])
            ->where(fn ($q) => $q->where('a_device_id', $device->id)->orWhere('b_device_id', $device->id))
            ->orderBy('id')->get();
        $other = fn (Link $l) => $l->a_device_id === $device->id ? $l->bDevice : $l->aDevice;
        if ($device->parent_device_id !== null) {
            return $links->filter(fn (Link $l) => $other($l)?->id === $device->parent_device_id)->values()->all();
        }
        $internet = $links->filter(fn (Link $l) => $other($l)?->device_type === DeviceType::Internet);
        if ($internet->isNotEmpty()) {
            return $internet->values()->all();
        }
        // With several and no parent, which one is up is a guess.
        if ($links->count() !== 1 || ($to = $other($links[0])) === null) {
            return [];
        }
        // An internet device is the top, so its link can only go down. That link is what it's for.
        $use = $device->device_type === DeviceType::Internet
            || (! $this->isBehind($to, $device) && ($device->device_type !== DeviceType::Router || $this->reachesInternet($to->id, $device->id)));

        return $use ? [$links[0]] : [];
    }

    /** Whether `$device` is behind `$above`, going by parents. */
    private function isBehind(Device $device, Device $above): bool
    {
        $seen = [];
        for ($id = $device->parent_device_id; $id !== null && ! isset($seen[$id]); $id = Device::whereKey($id)->value('parent_device_id')) {
            if ($id === $above->id) {
                return true;
            }
            $seen[$id] = true;
        }

        return false;
    }

    /** Whether links lead from a device to an internet device without passing `$without`. */
    private function reachesInternet(int $id, int $without): bool
    {
        $next = [];
        foreach (Link::query()->toBase()->get(['a_device_id', 'b_device_id']) as $l) {
            $next[$l->a_device_id][] = $l->b_device_id;
            $next[$l->b_device_id][] = $l->a_device_id;
        }
        $internet = Device::where('device_type', DeviceType::Internet)->pluck('id')->flip();
        $seen = [$without => true, $id => true];
        for ($queue = [$id]; $queue !== [];) {
            $at = array_shift($queue);
            if (isset($internet[$at])) {
                return true;
            }
            foreach ($next[$at] ?? [] as $n) {
                if (! isset($seen[$n])) {
                    $seen[$n] = true;
                    $queue[] = $n;
                }
            }
        }

        return false;
    }

    /**
     * The device's own port whose description says it's the WAN, by the pattern the baselines use.
     *
     * @return array{device:int, id:int, flip:bool, title:string, labels:array{0:string,1:string}, mbps:?int}|null
     */
    private function wanPort(Device $device, int $from, int $to): ?array
    {
        $pattern = (string) config('mymate.baselines.wan_pattern', '^\s*wan[0-9]*([^[:alnum:]]|$)');
        $ids = NetworkInterface::where('device_id', $device->id)->whereRaw('description ~* ?', [$pattern])->pluck('id')->all();
        $if = NetworkInterface::find($this->busiest($ids, $from, $to));

        return $if === null ? null : [
            'device' => $device->id, 'id' => $if->id, 'flip' => false,
            'title' => "WAN port · {$device->name} {$if->name}", 'labels' => ['in', 'out'], 'mbps' => $if->speed_mbps ?: null,
        ];
    }

    /**
     * The port that carried the most traffic, of those with any readings: an import can leave links
     * on stand-in ports that nothing polls.
     *
     * @param  list<int>  $ids
     */
    private function busiest(array $ids, int $from, int $to): ?int
    {
        if ($ids === []) {
            return null;
        }
        $id = DB::table('interface_samples')->whereIn('interface_id', $ids)
            ->where('ts', '>=', $this->stamp($from))->where('ts', '<', $this->stamp($to))
            ->groupBy('interface_id')->havingRaw('count(bps_in) + count(bps_out) > 0')
            ->orderByRaw('coalesce(avg(bps_in), 0) + coalesce(avg(bps_out), 0) DESC')->orderBy('interface_id')
            ->value('interface_id');

        return $id === null ? null : (int) $id;
    }

    /** @param array<string, mixed> $context */
    private function linkOf(array $context): ?Link
    {
        $id = $context['link']['id'] ?? null;

        return $id === null ? null : Link::with(['aDevice', 'bDevice', 'aInterface', 'bInterface'])->find($id);
    }

    /**
     * Seconds per step: about 90 steps, each wide enough to hold a few readings (a step without any
     * is a hole in the graph), but never so wide that there are only a few steps left.
     */
    private function step(string $name, int $span, bool $sample): int
    {
        // Latency is saved once per history interval, however often devices are pinged. A traffic
        // reading is saved at every poll.
        $readings = $name === 'latency'
            ? 3 * ($sample ? 60 : max(5, (int) config('mymate.ping.history_interval', 60)))
            : 2 * ($sample ? 12 : $this->settings->getInt('poll.interval', 12));

        return max(30, (int) ceil($span / self::POINTS), min($readings, intdiv($span, 10)));
    }

    /**
     * A reading is the average of one sweep's pings, and its jitter their spread, so the outermost
     * smoke is half the jitter either side (as on the Smokeshow page).
     *
     * @return list<array{t:int, min:?float, p10:?float, p50:?float, p90:?float, max:?float, loss:?float}>
     */
    private function pings(int $deviceId, int $from, int $to, int $step): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT floor(extract(epoch FROM ts - ?::timestamp) / ?)::int AS i, avg(loss_pct) AS loss,
                   min(greatest(0, rtt_ms - coalesce(jitter_ms, 0) / 2)) FILTER (WHERE rtt_ms IS NOT NULL) AS min, max(rtt_ms + coalesce(jitter_ms, 0) / 2) AS max,
                   percentile_cont(ARRAY[0.1, 0.5, 0.9]) WITHIN GROUP (ORDER BY rtt_ms) AS p
            FROM ping_samples WHERE device_id = ? AND ts >= ? AND ts < ? GROUP BY 1
            SQL, [$this->stamp($from), $step, $deviceId, $this->stamp($from), $this->stamp($to)]);
        $by = [];
        foreach ($rows as $r) {
            $p = $r->p !== null ? array_map(fn ($v) => $v === 'NULL' ? null : (float) $v, explode(',', trim($r->p, '{}'))) : [null, null, null];
            $by[$r->i] = ['min' => self::f($r->min), 'p10' => $p[0], 'p50' => $p[1], 'p90' => $p[2], 'max' => self::f($r->max), 'loss' => self::f($r->loss)];
        }

        return $this->grid($from, $to, $step, $by, ['min' => null, 'p10' => null, 'p50' => null, 'p90' => null, 'max' => null, 'loss' => null]);
    }

    /** @return list<array{t:int, in:?float, out:?float}> bits per second */
    private function rates(int $interfaceId, int $from, int $to, int $step, bool $flip): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT floor(extract(epoch FROM ts - ?::timestamp) / ?)::int AS i, avg(bps_in) AS a, avg(bps_out) AS b
            FROM interface_samples WHERE interface_id = ? AND ts >= ? AND ts < ? GROUP BY 1
            SQL, [$this->stamp($from), $step, $interfaceId, $this->stamp($from), $this->stamp($to)]);
        $by = [];
        foreach ($rows as $r) {
            $by[$r->i] = $flip ? ['in' => self::f($r->b), 'out' => self::f($r->a)] : ['in' => self::f($r->a), 'out' => self::f($r->b)];
        }

        return $this->grid($from, $to, $step, $by, ['in' => null, 'out' => null]);
    }

    /**
     * @param  array<int, array<string, ?float>>  $by
     * @param  array<string, null>  $blank
     * @return list<array<string, mixed>>
     */
    private function grid(int $from, int $to, int $step, array $by, array $blank): array
    {
        $out = [];
        for ($i = 0; $from + $i * $step < $to; $i++) {
            $out[] = ['t' => $from + $i * $step] + ($by[$i] ?? $blank);
        }

        return $out;
    }

    /** Samples are stored in app time, without a zone. */
    private function stamp(int $t): string
    {
        return Carbon::createFromTimestamp($t, config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    private static function f(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }

    /** @param array<int, float> $v */
    private static function median(array $v): ?float
    {
        sort($v);

        return $v === [] ? null : $v[intdiv(count($v), 2)];
    }

    /** A graph as an inline picture that opens it in the app. */
    public static function picture(Graph $graph, string $src): string
    {
        return '[!['.MarkdownSafe::text($graph->alt)."]({$src})]({$graph->url})";
    }
}
