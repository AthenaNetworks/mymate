<?php

namespace App\Http\Controllers\Api;

use App\Actions\Discovery\CmrAddressTaken;
use App\Actions\Discovery\IgnoreCandidate;
use App\Actions\Discovery\PromoteCandidate;
use App\Actions\Discovery\RestoreCandidate;
use App\Actions\Discovery\TargetMapGone;
use App\Enums\DiscoveryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Discovery\ApproveCandidateRequest;
use App\Http\Resources\DeviceResource;
use App\Http\Resources\DiscoveryCandidateResource;
use App\Models\DiscoveryCandidate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class DiscoveryCandidateController extends Controller
{
    /** The review queue. Optional `?status=new|approved|ignored` filter. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = DiscoveryCandidate::query()->with('agent:id,name')->latest('last_seen');

        $status = $request->query('status');
        if (is_string($status) && DiscoveryStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        return DiscoveryCandidateResource::collection($query->get());
    }

    /**
     * Approve -> create (or reuse) the device + kick discovery/poll. The body may override where a
     * new device goes on the map (map_id, placement, placement_fill); see ApproveCandidateRequest.
     */
    public function approve(ApproveCandidateRequest $request, DiscoveryCandidate $candidate, PromoteCandidate $promote): JsonResponse
    {
        // Only identified hosts (SNMP/RouterOS) are promotable - there's nothing to poll
        // otherwise. Post-#7 these don't get queued, but legacy rows might still exist.
        // CMR candidates are the exception: they pair with the controller, which needs no credential.
        abort_if(
            $candidate->detected_method === null && ! $candidate->isCmr(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'This candidate was never identified via SNMP or RouterOS, so it cannot be promoted.'
        );

        try {
            $device = $promote($candidate, $request->validated());
        } catch (CmrAddressTaken $e) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage());
        } catch (TargetMapGone $e) {
            abort(Response::HTTP_CONFLICT, $e->getMessage());
        }

        return (new DeviceResource($device))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /** Ignore -> dismiss (never re-offered on re-scan). */
    public function ignore(DiscoveryCandidate $candidate, IgnoreCandidate $ignore): DiscoveryCandidateResource
    {
        return new DiscoveryCandidateResource($ignore($candidate));
    }

    /** Restore -> undo an Ignore, putting the candidate back in the queue as New. */
    public function restore(DiscoveryCandidate $candidate, RestoreCandidate $restore): DiscoveryCandidateResource
    {
        abort_if(
            $candidate->status !== DiscoveryStatus::Ignored,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Only an ignored candidate can be restored.'
        );

        return new DiscoveryCandidateResource($restore($candidate));
    }
}
