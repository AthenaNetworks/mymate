<?php

namespace App\Http\Controllers\Api\Tools;

use App\Enums\PollMethod;
use App\Http\Controllers\Controller;
use App\Jobs\Tools\RunLookingGlassJob;
use App\Models\Device;
use App\Services\LookingGlass\LookingGlass;
use App\Services\Tools\Targets;
use App\Services\Tools\ToolRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The router looking glass (FR-45). Operators list the routers an admin has opened to it and run
 * a command on one (tools.looking-glass.*, operator actions); the run is polled like the other
 * tools at tools.show. Opening or closing a router is an admin write (devices.looking-glass).
 *
 * Restricted operators never reach any of this: RestrictedAccess allows neither `tools.*` nor
 * this device route's writes.
 */
class LookingGlassController extends Controller
{
    /**
     * The routers to pick from. Operators get the enabled ones; an admin also gets every other
     * router My Mate could use (a RouterOS login, not behind an agent) so they can enable it.
     */
    public function routers(Request $request): JsonResponse
    {
        $admin = (bool) $request->user()?->isAdmin();
        $routerOs = fn (Builder $q) => $q->where('type', PollMethod::RouterOs->value);

        $devices = Device::query()
            ->where(function (Builder $q) use ($admin, $routerOs) {
                $q->where('looking_glass', true);
                if ($admin) {
                    $q->orWhere(fn (Builder $q) => $q->whereNull('agent_id')
                        ->where(fn (Builder $q) => $q->whereHas('credential', $routerOs)->orWhereHas('routerosCredential', $routerOs)));
                }
            })
            ->with(['credential', 'routerosCredential'])
            ->orderBy('name')
            ->limit(500)
            ->get();

        return response()->json(['data' => $devices->map(function (Device $d): array {
            $reason = LookingGlass::ineligibleReason($d);

            return [
                'id' => $d->id,
                'name' => $d->name,
                'mgmt_ip' => $d->mgmt_ip,
                'os_version' => $d->os_version,
                'enabled' => (bool) $d->looking_glass,
                'ready' => $reason === null,
                'reason' => $d->looking_glass ? $reason : null,
            ];
        })->values()]);
    }

    /** Admin: open a router to the looking glass, or close it. */
    public function setRouter(Request $request, Device $device): JsonResponse
    {
        $v = $request->validate(['enabled' => ['required', 'boolean']]);
        $device->forceFill(['looking_glass' => (bool) $v['enabled']])->save();

        return response()->json(['id' => $device->id, 'enabled' => (bool) $device->looking_glass, 'reason' => LookingGlass::ineligibleReason($device)]);
    }

    public function start(Request $request): JsonResponse
    {
        $v = $request->validate([
            'device_id' => ['required', 'integer'],
            'command' => ['required', Rule::in(LookingGlass::COMMANDS)],
            'target' => ['nullable', 'string', 'max:253'],
            'count' => ['sometimes', 'integer', 'between:1,'.LookingGlass::MAX_PINGS],
        ]);

        $device = Device::query()->whereKey($v['device_id'])->where('looking_glass', true)->first();
        if ($device === null) {
            throw ValidationException::withMessages(['device_id' => 'Pick a router that is enabled as a looking glass.']);
        }
        $reason = LookingGlass::ineligibleReason($device);
        if ($reason !== null) {
            throw ValidationException::withMessages(['device_id' => $reason]);
        }

        $target = $this->target($v['command'], trim((string) ($v['target'] ?? '')));

        $lock = Cache::lock(RunLookingGlassJob::lockName($device->id), 150);
        if (! $lock->get()) {
            return response()->json(['message' => 'That router is already running a looking-glass command. Try again in a moment.'], 429);
        }

        $runId = (string) Str::uuid();
        ToolRun::start($runId, 'looking-glass', $target ?? $v['command'], $request->user()->id, ['command' => $v['command']]);
        RunLookingGlassJob::dispatch($runId, $device->id, $v['command'], $target, (int) ($v['count'] ?? 5), $lock->owner());

        return response()->json(['run_id' => $runId, 'kind' => 'looking-glass', 'status' => 'running'], 202);
    }

    /**
     * What the command runs against, validated and normalised: an IP for ping and traceroute (a
     * host name is resolved here first), an IP or prefix for a route lookup, nothing for BGP.
     */
    private function target(string $command, string $input): ?string
    {
        if ($command === 'bgp') {
            return null;
        }
        if ($command === 'route') {
            if (filter_var($input, FILTER_VALIDATE_IP) !== false) {
                return $input;
            }
            if (preg_match('#^([0-9a-f:.]+)/(\d{1,3})$#i', $input, $m) && filter_var($m[1], FILTER_VALIDATE_IP) !== false
                && (int) $m[2] <= (str_contains($m[1], ':') ? 128 : 32)) {
                return LookingGlass::coveringPrefixes($input)[0];
            }
            throw ValidationException::withMessages(['target' => 'Enter an IP address or prefix, like 1.1.1.1 or 1.1.1.0/24.']);
        }

        if (! Targets::isHost($input)) {
            throw ValidationException::withMessages(['target' => 'Enter an IP address or host name.']);
        }
        if (filter_var($input, FILTER_VALIDATE_IP) !== false) {
            return $input;
        }
        $ip = gethostbyname($input);
        if ($ip === $input || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $v6 = @dns_get_record($input, DNS_AAAA);
            $ip = is_array($v6) && isset($v6[0]['ipv6']) ? $v6[0]['ipv6'] : null;
        }
        if ($ip === null) {
            throw ValidationException::withMessages(['target' => "{$input} doesn't resolve."]);
        }

        return $ip;
    }
}
