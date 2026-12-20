<?php

namespace App\Http\Controllers\Api;

use App\Actions\Links\AcceptLinkSuggestion;
use App\Actions\Links\RecordNeighbors;
use App\Http\Controllers\Controller;
use App\Http\Resources\LinkResource;
use App\Http\Resources\LinkSuggestionResource;
use App\Models\LinkSuggestion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The suggested-links review queue (GitHub #85). Accepting draws the link, ignoring keeps it out of
 * the queue for good (it stays ignored when it's seen again), and restore undoes an ignore. The
 * writes are admin-only through RestrictWritesToAdmins, like the discovery candidates.
 */
class LinkSuggestionController extends Controller
{
    /**
     * Optional `?status=new|ignored` (default new). Ones a link drawn since covers are hidden.
     * Sorted by device name then port (left end first, as the resource orders the ends), so the
     * list stays put between discovery passes.
     */
    public function index(Request $request, RecordNeighbors $neighbors): AnonymousResourceCollection
    {
        $status = $request->query('status') === 'ignored' ? 'ignored' : 'new';
        $rows = LinkSuggestion::where('status', $status)
            ->with(['aDevice:id,name,alias,mgmt_ip', 'bDevice:id,name,alias,mgmt_ip', 'aInterface:id,name', 'bInterface:id,name'])
            ->get()
            ->reject(fn (LinkSuggestion $s) => $neighbors->covered($s->a_device_id, $s->a_interface_id, $s->b_device_id, $s->b_interface_id))
            ->sort(function (LinkSuggestion $x, LinkSuggestion $y): int {
                [$xa, $xb] = LinkSuggestionResource::ends($x);
                [$ya, $yb] = LinkSuggestionResource::ends($y);

                return LinkSuggestionResource::compareEnds($xa, $ya) ?: LinkSuggestionResource::compareEnds($xb, $yb) ?: $x->id <=> $y->id;
            })
            ->values();

        return LinkSuggestionResource::collection($rows);
    }

    public function accept(LinkSuggestion $suggestion, AcceptLinkSuggestion $accept): JsonResponse
    {
        $link = $accept($suggestion);

        return $link === null
            ? response()->json(['data' => null])
            : (new LinkResource($link))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Accept every new suggestion at once, or with `ids` only those (what a search on the
     * Discovery page shows). An id that is gone or no longer new is skipped.
     */
    public function acceptAll(Request $request, AcceptLinkSuggestion $accept): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['sometimes', 'array', 'max:5000'],
            'ids.*' => ['integer'],
        ]);

        $created = 0;
        $query = LinkSuggestion::where('status', 'new')->orderBy('id');
        if (array_key_exists('ids', $data)) {
            $query->whereIn('id', $data['ids']);
        }
        foreach ($query->get() as $s) {
            $s = $s->fresh(); // an earlier accept may have removed it as covered
            if ($s !== null && $accept($s) !== null) {
                $created++;
            }
        }

        return response()->json(['data' => ['created' => $created]]);
    }

    /**
     * Ignore the listed suggestions at once (what the Discovery page shows). `ids` is required so
     * nothing the page didn't show is ignored; ones that are gone or no longer new are skipped.
     */
    public function ignoreAll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['present', 'array', 'max:5000'],
            'ids.*' => ['integer'],
        ]);

        $ignored = $data['ids'] === [] ? 0 : LinkSuggestion::where('status', 'new')
            ->whereIn('id', $data['ids'])
            ->update(['status' => 'ignored', 'updated_at' => now()]);

        return response()->json(['data' => ['ignored' => $ignored]]);
    }

    public function ignore(LinkSuggestion $suggestion): LinkSuggestionResource
    {
        $suggestion->update(['status' => 'ignored']);

        return new LinkSuggestionResource($suggestion->load(['aDevice', 'bDevice', 'aInterface', 'bInterface']));
    }

    public function restore(LinkSuggestion $suggestion): LinkSuggestionResource
    {
        abort_if($suggestion->status !== 'ignored', Response::HTTP_UNPROCESSABLE_ENTITY, 'Only an ignored suggestion can be restored.');
        $suggestion->update(['status' => 'new']);

        return new LinkSuggestionResource($suggestion->load(['aDevice', 'bDevice', 'aInterface', 'bInterface']));
    }
}
