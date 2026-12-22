<?php

namespace App\Http\Controllers\Api;

use App\Actions\Alerts\SuppressDeviceAlerts;
use App\Enums\AlertCondition;
use App\Http\Controllers\Controller;
use App\Http\Requests\AlertSuppressionRules;
use App\Http\Requests\StoreAlertSuppressionRequest;
use App\Http\Requests\UpdateAlertSuppressionsRequest;
use App\Http\Resources\AlertEventResource;
use App\Http\Resources\AlertSuppressionResource;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertSuppression;
use App\Support\AlertSuppressionSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Alert suppressed devices: still monitored, but their repeat alerts aren't sent for a while.
 * Everyone signed in can read the list (for devices they may see); changing it is admin-only
 * (RestrictWritesToAdmins).
 */
class AlertSuppressionController extends Controller
{
    private const HISTORY_DAYS = 30;

    private const LIST_LIMIT = 1000;

    private const HISTORY_LIMIT = 200;

    private const EVENT_LIMIT = 100;

    private const SUMMARY_ROWS = 5;

    /** `?state=ended` lists what ended in the last 30 days, otherwise what's in effect now. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $ended = $request->query('state') === 'ended';
        $query = self::visible()->with(['device', 'creator:id,name', 'ender:id,name'])->withCount('events as held_count');
        if ($ended) {
            $query->where(fn (Builder $q) => $q->whereNotNull('ended_at')->orWhere('expires_at', '<=', now()))
                ->whereRaw('coalesce(ended_at, expires_at) >= ?', [now()->subDays(self::HISTORY_DAYS)])
                ->orderByRaw('coalesce(ended_at, expires_at) desc')->limit(self::HISTORY_LIMIT);
        } else {
            $query->active()->orderByDesc('starts_at')->orderByDesc('id')->limit(self::LIST_LIMIT);
        }

        return AlertSuppressionResource::collection($query->get());
    }

    /** For the short card on the Alerts page: the devices whose alerts were held most recently. */
    public function summary(AlertSuppressionSettings $settings): JsonResponse
    {
        $auto = $settings->all();
        $recent = self::visible()->active()->with('device:id,name,mgmt_ip,status')
            ->withCount(['events as held_24h' => fn ($q) => $q->where('fired_at', '>=', now()->subDay())])
            ->withMax('events as last_held_at', 'fired_at')
            ->orderByRaw('last_held_at desc nulls last')->orderByDesc('starts_at')
            ->limit(self::SUMMARY_ROWS)->get();

        return response()->json(['data' => [
            'total' => self::visible()->active()->count(),
            'automatic' => [
                'enabled' => $auto['flapping_enabled'],
                // Without one of these nothing is ever found flapping, so the switch does nothing.
                'working' => $auto['flapping_enabled'] && AlertPolicy::where('enabled', true)
                    ->where('condition', AlertCondition::ConnectionHealth)->get(['id', 'params'])
                    ->contains(fn (AlertPolicy $p) => ! ($p->params['shadow'] ?? false)),
                'quiet_minutes' => $auto['flapping_quiet_minutes'],
            ],
            'devices' => $recent->map(fn (AlertSuppression $s) => [
                'id' => $s->id,
                'device_id' => $s->device_id,
                'device_name' => $s->device->name,
                'device_ip' => $s->device->mgmt_ip,
                'device_status' => $s->device->status->value,
                'source' => $s->source,
                'held_24h' => (int) $s->held_24h,
                'last_held_at' => $s->last_held_at !== null ? Carbon::parse($s->last_held_at)->toIso8601ZuluString() : null,
                'expires_at' => $s->expires_at,
            ])->all(),
        ]]);
    }

    /** The alerts one entry held, newest first. */
    public function events(AlertSuppression $alertSuppression): AnonymousResourceCollection
    {
        abort_unless($alertSuppression->device()->exists(), 404); // not one of this operator's devices

        return AlertEventResource::collection(
            AlertEvent::with(['policy:id,name,condition', 'acknowledgedBy:id,name'])
                ->where('alert_suppression_id', $alertSuppression->id)
                ->latest('fired_at')->limit(self::EVENT_LIMIT)->get()
        );
    }

    public function store(StoreAlertSuppressionRequest $request, SuppressDeviceAlerts $suppress): JsonResponse
    {
        $data = $request->validated();
        $result = $suppress($data['device_ids'], $data, $request->user()?->id);
        if ($result['ids'] === []) {
            throw ValidationException::withMessages(['device_ids' => 'None of these devices is being monitored, so there are no alerts to suppress.']);
        }

        return response()->json(['data' => ['added' => count($result['ids']), 'skipped' => $result['skipped']]], 201);
    }

    /**
     * Change one or several entries: a new duration (counted from now), reason or choices. One added
     * for flapping becomes the admin's: it ends when they said, not when the flapping does.
     */
    public function update(UpdateAlertSuppressionsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $changes = array_intersect_key($data, array_flip(['reason', 'conditions', 'outage_alert']));
        if (isset($data['minutes'])) {
            $changes['expires_at'] = now()->addMinutes((int) $data['minutes']);
        }

        $changed = 0;
        foreach (self::visible()->active()->whereKey($data['ids'])->get() as $entry) {
            $entry->update($changes + ($entry->isFlapping()
                ? ['source' => AlertSuppression::MANUAL, 'created_by' => $request->user()?->id, 'last_drop_at' => null, 'policy_ids' => null]
                : []));
            $changed++;
        }

        return response()->json(['data' => ['updated' => $changed]]);
    }

    /** End entries now. Whatever is still wrong is sent on the next evaluation, in one message. */
    public function stop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.AlertSuppressionRules::MAX_AT_ONCE],
            'ids.*' => ['integer'],
        ]);
        $stopped = self::visible()->active()->whereKey($data['ids'])->update([
            'ended_at' => now(),
            'end_reason' => AlertSuppression::STOPPED,
            'ended_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => ['stopped' => $stopped]]);
    }

    public function settings(AlertSuppressionSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->all() + ['choices' => AlertSuppressionSettings::choices()]]);
    }

    public function updateSettings(Request $request, AlertSuppressionSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'conditions' => ['required', 'array', 'min:1'],
            'conditions.*' => [Rule::in(AlertSuppressionSettings::choices())],
            'outage_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'flapping_enabled' => ['sometimes', 'boolean'],
            'flapping_quiet_minutes' => ['sometimes', 'integer', 'min:10', 'max:1440'],
            'flapping_max_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
        ]);
        $saved = $settings->save($data);
        if (! $saved['flapping_enabled']) {
            AlertSuppression::query()->active()->where('source', AlertSuppression::FLAPPING)
                ->update(['ended_at' => now(), 'end_reason' => AlertSuppression::SWITCHED_OFF, 'ended_by' => $request->user()?->id]);
        }

        return response()->json(['data' => $saved + ['choices' => AlertSuppressionSettings::choices()]]);
    }

    /** Entries for devices this operator may see: Device's own visibility scope does the limiting. */
    private static function visible(): Builder
    {
        return AlertSuppression::query()->whereHas('device');
    }
}
