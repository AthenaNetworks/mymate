<?php

namespace App\Http\Controllers\Api;

use App\Actions\History\GetInterfaceSamples;
use App\Actions\Sites\UpdateSiteLink;
use App\Http\Controllers\Concerns\ResolvesSampleWindow;
use App\Http\Controllers\Controller;
use App\Http\Requests\SiteLink\UpdateSiteLinkRequest;
use App\Models\SiteLink;
use App\Support\SiteLinkLiveness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Site-to-site backhauls: binding an end / setting the intended role, and the two-direction
 * throughput series behind the geo map's hover and click drill-down (GitHub #94).
 *
 * Reads are open to any unrestricted operator (restricted operators are refused by
 * RestrictedAccess); the write is gated to admins by the global RestrictWritesToAdmins
 * middleware, like every other management route.
 */
class SiteLinkController extends Controller
{
    use ResolvesSampleWindow;

    public function update(UpdateSiteLinkRequest $request, SiteLink $siteLink, UpdateSiteLink $updateSiteLink): JsonResponse
    {
        $link = $updateSiteLink($siteLink, $request->validated());

        return response()->json(['data' => $this->payload($link)]);
    }

    /**
     * GET /api/site-links/{siteLink}/throughput?from&to
     *
     * One series per direction, composited from the two bound ends' samples: A->B is what leaves
     * A (or arrives at B, whichever reports), B->A the reverse. Same bucketing/window rules as
     * the interface charts, so a link's history and an interface's history agree.
     */
    public function throughput(Request $request, SiteLink $siteLink, GetInterfaceSamples $samples): JsonResponse
    {
        [$from, $to] = $this->window($request);

        $siteLink->load(SiteLink::livenessRelations());
        $a = $siteLink->aEnd();
        $b = $siteLink->bEnd();
        $capAb = $siteLink->effCapacityAbMbps();
        $capBa = $siteLink->effCapacityBaMbps();

        $aRows = $a !== null ? collect($samples($a->id, $from, $to))->keyBy('ts') : collect();
        $bRows = $b !== null ? collect($samples($b->id, $from, $to))->keyBy('ts') : collect();

        $series = $aRows->keys()
            ->merge($bRows->keys())
            ->unique()
            ->sort()
            ->values()
            ->map(function (string $ts) use ($aRows, $bRows, $capAb, $capBa): array {
                $aRow = $aRows->get($ts);
                $bRow = $bRows->get($ts);

                $abBps = SiteLinkLiveness::maxOrNull([$aRow['bps_out'] ?? null, $bRow['bps_in'] ?? null]);
                $baBps = SiteLinkLiveness::maxOrNull([$bRow['bps_out'] ?? null, $aRow['bps_in'] ?? null]);

                return [
                    'ts' => $ts,
                    'bps_ab' => $abBps !== null ? (int) round($abBps) : null,
                    'bps_ba' => $baBps !== null ? (int) round($baBps) : null,
                    'util_ab' => SiteLinkLiveness::utilPercent($abBps, $capAb),
                    'util_ba' => SiteLinkLiveness::utilPercent($baBps, $capBa),
                ];
            })
            ->values();

        return response()->json([
            'data' => $series,
            'meta' => [
                'site_link_id' => $siteLink->id,
                'a_interface_id' => $a?->id,
                'b_interface_id' => $b?->id,
                'capacity_ab_mbps' => $capAb,
                'capacity_ba_mbps' => $capBa,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(SiteLink $link): array
    {
        $link->load(SiteLink::livenessRelations());

        return [
            'id' => $link->id,
            'site_a_id' => $link->site_a_id,
            'site_b_id' => $link->site_b_id,
            'media_type' => $link->media_type,
            'media_type_manual' => $link->media_type_manual,
            'role' => $link->role,
            'a_interface_id' => $link->a_interface_id,
            'b_interface_id' => $link->b_interface_id,
            'binding_source' => $link->binding_source,
            'verified_at' => $link->verified_at?->toIso8601String(),
        ] + SiteLinkLiveness::evaluate($link);
    }
}
