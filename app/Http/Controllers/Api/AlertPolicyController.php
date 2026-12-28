<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Alert\StoreAlertPolicyRequest;
use App\Http\Requests\Alert\UpdateAlertPolicyRequest;
use App\Http\Resources\AlertPolicyResource;
use App\Models\AlertPolicy;
use App\Support\DeviceScope;
use App\Support\ScopeCoverage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/** Alert policy CRUD. The list also says what each policy's scope covers (ScopeCoverage). */
class AlertPolicyController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        // firing_count: the list's "N firing" badges, counted here as the events list is capped.
        $policies = AlertPolicy::with('transports:id')
            ->withCount(['events as firing_count' => fn ($q) => $q->where('status', 'firing')->notHeld()])
            ->latest()->get();
        $coverage = ScopeCoverage::forScopes($policies->mapWithKeys(fn (AlertPolicy $p) => [$p->id => $p->scope])->all());
        foreach ($policies as $policy) {
            $policy->coverage = $coverage[$policy->id];
        }

        return AlertPolicyResource::collection($policies);
    }

    public function store(StoreAlertPolicyRequest $request): JsonResponse
    {
        $data = $request->validated();
        $policy = AlertPolicy::create([
            'name' => $data['name'],
            'condition' => $data['condition'],
            'params' => $data['params'] ?? [],
            'scope' => DeviceScope::normalize(DeviceScope::fromRequest($request)),
            'overrides_fleet_wide' => $data['overrides_fleet_wide'] ?? null,
            'enabled' => $data['enabled'] ?? true,
        ]);
        $policy->transports()->sync($data['transport_ids'] ?? []);

        return (new AlertPolicyResource($policy->load('transports:id')))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateAlertPolicyRequest $request, AlertPolicy $alertPolicy): AlertPolicyResource
    {
        $data = $request->validated();
        if ($request->exists('scope')) {
            $data['scope'] = DeviceScope::normalize(DeviceScope::fromRequest($request));
        }
        $alertPolicy->update(array_intersect_key($data, array_flip(['name', 'condition', 'params', 'scope', 'overrides_fleet_wide', 'enabled'])));

        if (array_key_exists('transport_ids', $data)) {
            $alertPolicy->transports()->sync($data['transport_ids'] ?? []);
        }

        return new AlertPolicyResource($alertPolicy->load('transports:id'));
    }

    public function destroy(AlertPolicy $alertPolicy): Response
    {
        $alertPolicy->delete();

        return response()->noContent();
    }
}
