<?php

namespace App\Http\Controllers\Api;

use App\Actions\Topology\SettleTopology;
use App\Http\Controllers\Controller;
use App\Services\Topology\TopologyCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settling by hand what the topology check can't. Admin-only (RestrictWritesToAdmins). What was
 * settled comes with the check itself, as each device's `mark`.
 */
class TopologyMarkController extends Controller
{
    public function preview(Request $request, SettleTopology $settle): JsonResponse
    {
        $in = $this->input($request);

        return response()->json(['data' => $settle->preview($in['kind'], $in['items'])]);
    }

    public function store(Request $request, SettleTopology $settle): JsonResponse
    {
        $in = $this->input($request);

        return response()->json(['data' => $settle->settle($in['kind'], $in['items'], trim($in['note'] ?? '') ?: null, $request->user())]);
    }

    public function reopen(Request $request, SettleTopology $settle): JsonResponse
    {
        $ids = $request->validate([
            'devices' => ['required', 'array', 'min:1', 'max:1000'],
            'devices.*' => ['integer', 'distinct'],
        ])['devices'];

        return response()->json(['data' => ['reopened' => $settle->reopen(array_map(intval(...), $ids))]]);
    }

    /** @return array{kind: string, note?: ?string, items: list<array<string, mixed>>} */
    private function input(Request $request): array
    {
        $in = $request->validate([
            'kind' => ['required', Rule::in(TopologyCheck::SETTLED)],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.device' => ['required', 'integer', 'distinct'],
            // From the check: what the operator was looking at.
            'items.*.state' => ['required', 'string', 'max:64'],
            // Where it is, when that isn't what's recorded. Only when confirming.
            'items.*.place' => ['sometimes', 'nullable', 'array:on,port,own_port,link', Rule::prohibitedIf($request->input('kind') !== TopologyCheck::CONFIRMED)],
            'items.*.place.on' => ['required_with:items.*.place', 'integer'],
            'items.*.place.port' => ['sometimes', 'nullable', 'integer'],
            'items.*.place.own_port' => ['sometimes', 'nullable', 'integer'],
            'items.*.place.link' => ['sometimes', 'boolean'],
        ]);
        $int = fn (mixed $x) => $x !== null ? (int) $x : null;
        $in['items'] = array_map(fn (array $i) => ['device' => (int) $i['device'], 'state' => $i['state'], 'place' => isset($i['place']) ? [
            'on' => (int) $i['place']['on'], 'port' => $int($i['place']['port'] ?? null), 'own_port' => $int($i['place']['own_port'] ?? null), 'link' => (bool) ($i['place']['link'] ?? false),
        ] : null], array_values($in['items']));

        return $in;
    }
}
