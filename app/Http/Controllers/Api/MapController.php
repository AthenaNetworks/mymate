<?php

namespace App\Http\Controllers\Api;

use App\Actions\Maps\ExportMap;
use App\Actions\Maps\ImportMap;
use App\Http\Controllers\Controller;
use App\Http\Requests\Map\StoreMapRequest;
use App\Http\Requests\Map\UpdateMapRequest;
use App\Http\Resources\DeviceResource;
use App\Http\Resources\MapLinkResource;
use App\Http\Resources\MapResource;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Link;
use App\Models\Map;
use App\Models\MapLayoutSnapshot;
use App\Models\MapLink;
use App\Models\MapLinkPosition;
use App\Models\MapImage;
use App\Models\MapNote;
use App\Support\DeviceGeo;
use App\Support\MapDetail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Multiple maps. `index` is the (flat) map tree; `show` returns one
 * map's device placements + its inter-map links (a link whose other end is on a
 * different map) so the canvas can draw a connector that navigates there.
 */
class MapController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return MapResource::collection(
            Map::withCount('positions')->orderBy('position')->orderBy('name')->get(),
        );
    }

    public function store(StoreMapRequest $request): JsonResponse
    {
        $map = Map::create($request->validated());

        return (new MapResource($map->loadCount('positions')))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateMapRequest $request, Map $map): MapResource
    {
        $map->update($request->validated());

        return new MapResource($map->loadCount('positions'));
    }

    public function destroy(Map $map): Response|JsonResponse
    {
        if ($map->is_default) {
            return response()->json(['message' => 'The default map cannot be deleted.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $map->delete(); // cascade drops its device_map_positions, never the devices

        return response()->noContent();
    }

    /** One map's device placements + inter-map links (for the canvas). */
    public function show(Map $map): JsonResponse
    {
        return response()->json(['data' => MapDetail::build($map) + ['outside_parents' => MapDetail::outsideParents($map)]]);
    }

    /**
     * The devices placed on this map, as full rows. The canvas used to filter these out of the
     * whole fleet (GitHub #22); now it only pulls what it draws. Not paged on purpose: a map
     * renders every node it has. Device visibility still applies on top of the map's own.
     */
    public function devices(Map $map): AnonymousResourceCollection
    {
        $devices = Device::query()
            ->whereIn('devices.id', $map->positions()->select('device_id'))
            ->with(['parent:id,name', 'site'])
            ->withCount('mapPositions')
            ->orderBy('name')
            ->get();
        DeviceGeo::apply($devices, loadAncestors: true);

        return DeviceResource::collection($devices);
    }

    /** Save a device's position on this map. */
    public function savePosition(Request $request, Map $map, Device $device): JsonResponse
    {
        $data = $request->validate(['x' => ['required', 'numeric'], 'y' => ['required', 'numeric']]);

        DeviceMapPosition::updateOrCreate(
            ['device_id' => $device->id, 'map_id' => $map->id],
            ['x' => $data['x'], 'y' => $data['y']],
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Persist the positions of many nodes on this map at once - everything a single gesture
     * moved (a multi-select drag, an auto-layout) - in one transaction, so a group drag can't
     * half-save and a refresh mid-flight can't see a partial layout (GitHub #44). Any mix of
     * device placements, inter-map portals, child-map nodes and notes; each list is optional.
     */
    public function savePositions(Request $request, Map $map): JsonResponse
    {
        $data = $request->validate([
            'devices' => ['sometimes', 'array', 'max:2000'],
            'devices.*.id' => ['required', 'integer', 'exists:devices,id'],
            'devices.*.x' => ['required', 'numeric'],
            'devices.*.y' => ['required', 'numeric'],
            'portals' => ['sometimes', 'array', 'max:2000'],
            'portals.*.link_id' => ['required', 'integer', 'exists:links,id'],
            'portals.*.x' => ['required', 'numeric'],
            'portals.*.y' => ['required', 'numeric'],
            'child_maps' => ['sometimes', 'array', 'max:2000'],
            'child_maps.*.id' => ['required', 'integer', Rule::exists('maps', 'id')->where('parent_map_id', $map->id)],
            'child_maps.*.x' => ['required', 'numeric'],
            'child_maps.*.y' => ['required', 'numeric'],
            'notes' => ['sometimes', 'array', 'max:2000'],
            'notes.*.id' => ['required', 'integer', Rule::exists('map_notes', 'id')->where('map_id', $map->id)],
            'notes.*.x' => ['required', 'numeric'],
            'notes.*.y' => ['required', 'numeric'],
            'images' => ['sometimes', 'array', 'max:2000'],
            'images.*.id' => ['required', 'integer', Rule::exists('map_images', 'id')->where('map_id', $map->id)],
            'images.*.x' => ['required', 'numeric'],
            'images.*.y' => ['required', 'numeric'],
        ]);

        $saved = DB::transaction(function () use ($data, $map): int {
            $n = 0;
            foreach ($data['devices'] ?? [] as $d) {
                DeviceMapPosition::updateOrCreate(
                    ['device_id' => $d['id'], 'map_id' => $map->id],
                    ['x' => $d['x'], 'y' => $d['y']],
                );
                $n++;
            }
            foreach ($data['portals'] ?? [] as $p) {
                MapLinkPosition::updateOrCreate(
                    ['map_id' => $map->id, 'link_id' => $p['link_id']],
                    ['x' => $p['x'], 'y' => $p['y']],
                );
                $n++;
            }
            foreach ($data['child_maps'] ?? [] as $c) {
                Map::whereKey($c['id'])->where('parent_map_id', $map->id)->update(['node_x' => $c['x'], 'node_y' => $c['y']]);
                $n++;
            }
            foreach ($data['notes'] ?? [] as $note) {
                MapNote::whereKey($note['id'])->where('map_id', $map->id)->update(['x' => $note['x'], 'y' => $note['y']]);
                $n++;
            }
            foreach ($data['images'] ?? [] as $image) {
                MapImage::whereKey($image['id'])->where('map_id', $map->id)->update(['x' => $image['x'], 'y' => $image['y']]);
                $n++;
            }

            return $n;
        });

        return response()->json(['ok' => true, 'saved' => $saved]);
    }

    /** Persist where an inter-map link's portal node sits on this map (drag to move). */
    public function saveLinkPosition(Request $request, Map $map, Link $link): JsonResponse
    {
        $data = $request->validate(['x' => ['required', 'numeric'], 'y' => ['required', 'numeric']]);

        MapLinkPosition::updateOrCreate(
            ['map_id' => $map->id, 'link_id' => $link->id],
            ['x' => $data['x'], 'y' => $data['y']],
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Forget where an inter-map portal was placed on this map. A portal with no saved position is
     * drawn next to its device and follows it when the device moves; once dragged (alone or in a
     * group) it stays where it was put. Idempotent: resetting one that was never moved is a no-op.
     */
    public function resetLinkPosition(Map $map, Link $link): Response
    {
        MapLinkPosition::where('map_id', $map->id)->where('link_id', $link->id)->delete();

        return response()->noContent();
    }

    /** Place a device on this map. */
    public function addDevice(Request $request, Map $map): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer', 'exists:devices,id'],
            'x' => ['nullable', 'numeric'],
            'y' => ['nullable', 'numeric'],
        ]);

        DeviceMapPosition::firstOrCreate(
            ['device_id' => $data['device_id'], 'map_id' => $map->id],
            ['x' => $data['x'] ?? 0, 'y' => $data['y'] ?? 0],
        );

        return response()->json(['ok' => true], Response::HTTP_CREATED);
    }

    /** Remove a device from this map (the device + its links are untouched). */
    public function removeDevice(Map $map, Device $device): Response
    {
        DeviceMapPosition::where('map_id', $map->id)->where('device_id', $device->id)->delete();

        return response()->noContent();
    }

    // --- Child-map nodes + manual links (GitHub #9) -----------------------

    /** Place an existing map as a node on this map (nesting it as a child) at a position. */
    public function addChildMap(Request $request, Map $map): JsonResponse
    {
        $data = $request->validate([
            'child_map_id' => [
                'required', 'integer', Rule::exists('maps', 'id'),
                Rule::notIn([$map->id]), // a map can't be a node on itself
            ],
            'x' => ['nullable', 'numeric'],
            'y' => ['nullable', 'numeric'],
        ]);

        $child = Map::findOrFail($data['child_map_id']);
        // Guard against a cycle: the target can't be an ancestor of this map.
        abort_if($this->isAncestor($child, $map), Response::HTTP_UNPROCESSABLE_ENTITY, 'That would nest a map inside itself.');

        $child->update([
            'parent_map_id' => $map->id,
            'node_x' => $data['x'] ?? 0,
            'node_y' => $data['y'] ?? 0,
        ]);

        return response()->json(['ok' => true], Response::HTTP_CREATED);
    }

    /** Move a child-map node on this canvas. */
    public function saveChildPosition(Request $request, Map $map, Map $child): JsonResponse
    {
        abort_unless($child->parent_map_id === $map->id, Response::HTTP_NOT_FOUND);
        $data = $request->validate(['x' => ['required', 'numeric'], 'y' => ['required', 'numeric']]);
        $child->update(['node_x' => $data['x'], 'node_y' => $data['y']]);

        return response()->json(['ok' => true]);
    }

    /** Remove a child-map node from this canvas (detach it; the map itself is untouched). */
    public function removeChildMap(Map $map, Map $child): Response
    {
        if ($child->parent_map_id === $map->id) {
            // Drop any manual links on this canvas that touch the node, so no edge is left
            // pointing at a node that's no longer here. (Grouped so the map_id scope holds.)
            $map->mapLinks()
                ->where(fn ($q) => $q->where('a_map_id', $child->id)->orWhere('b_map_id', $child->id))
                ->delete();
            $child->update(['parent_map_id' => null, 'node_x' => null, 'node_y' => null]);
        }

        return response()->noContent();
    }

    /** Draw a manual link between two child-map nodes on this canvas. */
    public function storeMapLink(Request $request, Map $map): JsonResponse
    {
        $data = $request->validate([
            'a_map_id' => ['required', 'integer', Rule::exists('maps', 'id')->where('parent_map_id', $map->id)],
            'b_map_id' => ['required', 'integer', 'different:a_map_id', Rule::exists('maps', 'id')->where('parent_map_id', $map->id)],
            'a_handle' => ['sometimes', 'nullable', 'string', Rule::in(MapLink::HANDLES)],
            'b_handle' => ['sometimes', 'nullable', 'string', Rule::in(MapLink::HANDLES)],
            'media_type' => ['sometimes', 'nullable', Rule::in(MapLink::MEDIA_TYPES)],
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        $link = $map->mapLinks()->create($data);

        return (new MapLinkResource($link))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /** Update a manual link's medium / label / attachment sides. */
    public function updateMapLink(Request $request, Map $map, MapLink $mapLink): MapLinkResource
    {
        abort_unless($mapLink->map_id === $map->id, Response::HTTP_NOT_FOUND);
        $data = $request->validate([
            'media_type' => ['sometimes', 'nullable', Rule::in(MapLink::MEDIA_TYPES)],
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
            'a_handle' => ['sometimes', 'nullable', 'string', Rule::in(MapLink::HANDLES)],
            'b_handle' => ['sometimes', 'nullable', 'string', Rule::in(MapLink::HANDLES)],
        ]);
        $mapLink->update($data);

        return new MapLinkResource($mapLink);
    }

    /** Delete a manual link. */
    public function destroyMapLink(Map $map, MapLink $mapLink): Response
    {
        abort_unless($mapLink->map_id === $map->id, Response::HTTP_NOT_FOUND);
        $mapLink->delete();

        return response()->noContent();
    }

    /** Export this map's layout to a portable, secret-free JSON snapshot (GitHub #11). */
    public function export(Map $map, ExportMap $export): JsonResponse
    {
        return response()->json($export($map))
            ->header('Content-Disposition', 'attachment; filename="map-'.$map->id.'.json"');
    }

    /** Rebuild a map from an exported snapshot. Devices are matched by mgmt_ip or created. */
    public function import(Request $request, ImportMap $import): JsonResponse
    {
        $data = $request->validate([
            'version' => ['nullable', 'integer'],
            'map' => ['required', 'array'],
            'map.name' => ['required', 'string', 'max:255'],
            'devices' => ['nullable', 'array'],
            'links' => ['nullable', 'array'],
            'notes' => ['nullable', 'array'],
            'child_maps' => ['nullable', 'array'],
            'map_links' => ['nullable', 'array'],
        ]);

        $map = $import($data);

        return response()->json(['data' => ['id' => $map->id, 'name' => $map->name]], Response::HTTP_CREATED);
    }

    /** Add a free-text note to this map. */
    public function storeMapNote(Request $request, Map $map): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:500'],
            'x' => ['nullable', 'numeric'],
            'y' => ['nullable', 'numeric'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'background' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'size' => ['sometimes', 'nullable', 'in:sm,md,lg'],
            // A label on the geo map (GitHub #52): both or neither.
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $note = $map->mapNotes()->create([
            'text' => $data['text'], 'x' => $data['x'] ?? 0, 'y' => $data['y'] ?? 0,
            'color' => $data['color'] ?? null, 'background' => $data['background'] ?? null, 'size' => $data['size'] ?? null,
            'latitude' => $data['latitude'] ?? null, 'longitude' => $data['longitude'] ?? null,
        ]);

        return response()->json(['data' => $note->only(MapNote::API_FIELDS)], Response::HTTP_CREATED);
    }

    /** Update a note's text / position / colour. */
    public function updateMapNote(Request $request, Map $map, MapNote $mapNote): JsonResponse
    {
        abort_unless($mapNote->map_id === $map->id, Response::HTTP_NOT_FOUND);
        $data = $request->validate([
            'text' => ['sometimes', 'required', 'string', 'max:500'],
            'x' => ['sometimes', 'numeric'],
            'y' => ['sometimes', 'numeric'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'background' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'size' => ['sometimes', 'nullable', 'in:sm,md,lg'],
            // A label on the geo map (GitHub #52): both or neither.
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);
        $mapNote->update($data);

        return response()->json(['data' => $mapNote->only(MapNote::API_FIELDS)]);
    }

    /** Delete a note. */
    public function destroyMapNote(Map $map, MapNote $mapNote): Response
    {
        abort_unless($mapNote->map_id === $map->id, Response::HTTP_NOT_FOUND);
        $mapNote->delete();

        return response()->noContent();
    }

    /** Place a library image on this map (GitHub #53). */
    public function storeMapImage(Request $request, Map $map): JsonResponse
    {
        $data = $request->validate([
            'image_asset_id' => ['required', 'integer', 'exists:image_assets,id'],
            'x' => ['nullable', 'numeric'],
            'y' => ['nullable', 'numeric'],
            'width' => ['sometimes', 'numeric', 'between:8,4000'],
        ]);

        $image = $map->mapImages()->create([
            'image_asset_id' => $data['image_asset_id'],
            'x' => $data['x'] ?? 0, 'y' => $data['y'] ?? 0, 'width' => $data['width'] ?? 160,
        ]);

        return response()->json(['data' => $image->load('asset')->meta()], Response::HTTP_CREATED);
    }

    /** Move / resize a placed image. */
    public function updateMapImage(Request $request, Map $map, MapImage $mapImage): JsonResponse
    {
        abort_unless($mapImage->map_id === $map->id, Response::HTTP_NOT_FOUND);
        $data = $request->validate([
            'x' => ['sometimes', 'numeric'],
            'y' => ['sometimes', 'numeric'],
            'width' => ['sometimes', 'numeric', 'between:8,4000'],
        ]);
        $mapImage->update($data);

        return response()->json(['data' => $mapImage->load('asset')->meta()]);
    }

    /** Take an image off this map (the library keeps it). */
    public function destroyMapImage(Map $map, MapImage $mapImage): Response
    {
        abort_unless($mapImage->map_id === $map->id, Response::HTTP_NOT_FOUND);
        $mapImage->delete();

        return response()->noContent();
    }

    // --- Layout undo stack -----------------------------------------------

    /** Snapshot the map's current device positions onto the undo stack (called before a tidy). */
    public function storeLayoutSnapshot(Request $request, Map $map): JsonResponse
    {
        $note = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:120']])['note'] ?? null;

        $positions = DeviceMapPosition::where('map_id', $map->id)
            ->get(['device_id', 'x', 'y'])
            ->mapWithKeys(fn ($p) => [$p->device_id => ['x' => $p->x, 'y' => $p->y]])
            ->all();

        MapLayoutSnapshot::create(['map_id' => $map->id, 'positions' => $positions, 'note' => $note]);

        // Keep only the newest few so the stack can't grow without bound.
        $keep = MapLayoutSnapshot::where('map_id', $map->id)->orderByDesc('id')->limit(20)->pluck('id');
        MapLayoutSnapshot::where('map_id', $map->id)->whereNotIn('id', $keep)->delete();

        return response()->json(['count' => MapLayoutSnapshot::where('map_id', $map->id)->count()], Response::HTTP_CREATED);
    }

    /** Roll back: pop the newest snapshot, restore its positions, return them + how many remain. */
    public function undoLayout(Map $map): JsonResponse
    {
        $snap = MapLayoutSnapshot::where('map_id', $map->id)->orderByDesc('id')->first();
        if ($snap === null) {
            return response()->json(['message' => 'Nothing to undo on this map.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        foreach ($snap->positions as $deviceId => $xy) {
            DeviceMapPosition::updateOrCreate(
                ['map_id' => $map->id, 'device_id' => (int) $deviceId],
                ['x' => $xy['x'], 'y' => $xy['y']],
            );
        }
        $positions = $snap->positions;
        $snap->delete();

        return response()->json([
            'positions' => $positions,
            'remaining' => MapLayoutSnapshot::where('map_id', $map->id)->count(),
        ]);
    }

    /** How many undo steps are available for this map (drives the Undo button). */
    public function layoutSnapshotCount(Map $map): JsonResponse
    {
        return response()->json(['count' => MapLayoutSnapshot::where('map_id', $map->id)->count()]);
    }

    /** True when $candidate is $map itself or an ancestor of it (cycle guard for nesting). */
    private function isAncestor(Map $candidate, Map $map): bool
    {
        for ($m = $map; $m !== null; $m = $m->parent) {
            if ($m->id === $candidate->id) {
                return true;
            }
        }

        return false;
    }
}
