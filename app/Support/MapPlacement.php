<?php

namespace App\Support;

use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\MapImage;
use App\Models\MapLinkPosition;
use App\Models\MapNote;

/**
 * Where a device added to a map by discovery lands, so a batch of new devices doesn't pile up on
 * one spot and doesn't land on top of anything already there.
 *
 * Sizes: a device card is ~208px wide (DeviceNode's 12.5rem plus its frame) and ~100-130px tall,
 * so a slot is 240 x 144 - the card with room around it. Both are multiples of 16, the map's
 * default snap grid (MAP_GRID_DEFAULT_SIZE in resources/js/lib/shellStore.ts), and every slot is
 * snapped to that grid. The grid size is a per-browser setting the server can't see; a slot on
 * the 16px grid is also on the 8px and 4px grids, and a user on a coarser grid gets a card that
 * snaps into line the first time it is dragged.
 *
 * Everything on the map is avoided: device cards and child-map nodes (taken as slot-sized), and
 * notes, images and moved inter-map portals at their own size (an image's stored width and its
 * aspect ratio; notes and portals have no stored size, so a typical one is assumed), plus a slot's
 * margin. A portal that was never moved is drawn beside its device and follows it, so the card's
 * slot already covers most of it.
 *
 * The line the device goes on is taken from the cards (devices and child maps) when there are
 * any, else from whatever else is on the map:
 *
 *  - right:  down the right-hand column, from the top row;
 *  - left:   down the left-hand column, from the top row;
 *  - bottom: along the bottom row, from the left-hand column;
 *  - top:    along the top row, from the left-hand column.
 *
 * Fill mode: 'gaps' walks the outermost column or row of cards and takes its first free slot (a
 * gap, else the end of it); 'new' starts a fresh column or row just beyond everything on the map.
 * The next device added with 'gaps' then continues down (or along) that new line.
 *
 * An empty map starts at 0,0. Positions are top-left corners, as React Flow stores them.
 */
class MapPlacement
{
    public const EDGES = ['right', 'left', 'bottom', 'top'];

    public const DEFAULT = 'right';

    public const FILLS = ['gaps', 'new'];

    public const DEFAULT_FILL = 'gaps';

    public const SLOT_W = 240;

    public const SLOT_H = 144;

    /** The map's default snap grid, px (MAP_GRID_DEFAULT_SIZE in the frontend). */
    public const SNAP = 16;

    /** Room kept between a placed card and a note, image or portal (a slot less its card). */
    private const MARGIN = 32;

    /** Assumed size of a note (max 16rem wide, a line or two) and a portal pill, which store none. */
    private const NOTE_W = 256;

    private const NOTE_H = 48;

    private const PORTAL_W = 208;

    private const PORTAL_H = 48;

    private const MAX_STEPS = 10000; // a map would need 10k cards in one line to run out

    /**
     * Where a device goes: its stored position when it has one and that spot is free, else the
     * next free slot along $edge. 0,0 counts as no stored position - it's the column default every
     * new device starts with, not a place anyone chose.
     *
     * @return array{x: float, y: float}
     */
    public function positionFor(int $mapId, float $storedX, float $storedY, string $edge, string $fill = self::DEFAULT_FILL): array
    {
        if (($storedX !== 0.0 || $storedY !== 0.0) && ! $this->overlaps($storedX, $storedY, $this->items($mapId))) {
            return ['x' => $storedX, 'y' => $storedY];
        }

        return $this->nextSlot($mapId, $edge, $fill);
    }

    /** @return array{x: float, y: float} */
    public function nextSlot(int $mapId, string $edge, string $fill = self::DEFAULT_FILL): array
    {
        $items = $this->items($mapId);
        if ($items === []) {
            return ['x' => 0.0, 'y' => 0.0];
        }

        $edge = in_array($edge, self::EDGES, true) ? $edge : self::DEFAULT;
        $new = $fill === 'new';

        // The line's anchor: the cards when there are any, else everything.
        $cards = array_values(array_filter($items, fn (array $i) => $i['card']));
        $anchor = $cards !== [] ? $cards : $items;
        $ax = array_column($anchor, 'x');
        $ay = array_column($anchor, 'y');
        // The far side of everything, for a new line beyond it.
        $right = max(array_map(fn (array $i) => $i['x'] + $i['w'], $items));
        $bottom = max(array_map(fn (array $i) => $i['y'] + $i['h'], $items));
        $left = min(array_column($items, 'x'));
        $top = min(array_column($items, 'y'));

        // The line to walk: a fixed column (stepping down) or a fixed row (stepping right).
        [$x, $y, $dx, $dy] = match ($edge) {
            'right' => [$new ? $this->snapUp($right) : $this->snap(max($ax)), $this->snap(min($ay)), 0, self::SLOT_H],
            'left' => [$new ? $this->snapDown($left) - self::SLOT_W : $this->snap(min($ax)), $this->snap(min($ay)), 0, self::SLOT_H],
            'bottom' => [$this->snap(min($ax)), $new ? $this->snapUp($bottom) : $this->snap(max($ay)), self::SLOT_W, 0],
            'top' => [$this->snap(min($ax)), $new ? $this->snapDown($top) - self::SLOT_H : $this->snap(min($ay)), self::SLOT_W, 0],
        };

        for ($i = 0; $i < self::MAX_STEPS; $i++) {
            if (! $this->overlaps($x, $y, $items)) {
                return ['x' => $x + 0.0, 'y' => $y + 0.0];
            }
            $x += $dx;
            $y += $dy;
        }

        return ['x' => $x + 0.0, 'y' => $y + 0.0];
    }

    /**
     * Everything on the map, as boxes. Device cards and child maps take a whole slot; the rest is
     * its own size plus a margin.
     *
     * @return list<array{x: float, y: float, w: float, h: float, card: bool}>
     */
    private function items(int $mapId): array
    {
        $items = [];
        $box = fn (float $x, float $y, float $w, float $h, bool $card = false) => ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'card' => $card];

        foreach (DeviceMapPosition::where('map_id', $mapId)->get(['x', 'y']) as $p) {
            $items[] = $box((float) $p->x, (float) $p->y, self::SLOT_W, self::SLOT_H, true);
        }

        // Child-map nodes. One never moved is drawn where MapCanvas puts it: a 5-wide grid from 40,40.
        $children = Map::withoutGlobalScopes()->where('parent_map_id', $mapId)->get(['id', 'node_x', 'node_y']);
        foreach ($children->values() as $i => $c) {
            $x = $c->node_x ?? 40 + ($i % 5) * 240;
            $y = $c->node_y ?? 40 + intdiv($i, 5) * 140;
            $items[] = $box((float) $x, (float) $y, self::SLOT_W, self::SLOT_H, true);
        }

        foreach (MapNote::where('map_id', $mapId)->get(['x', 'y']) as $n) {
            $items[] = $box((float) $n->x, (float) $n->y, self::NOTE_W + self::MARGIN, self::NOTE_H + self::MARGIN);
        }

        foreach (MapImage::where('map_id', $mapId)->with('asset:id,width,height')->get(['x', 'y', 'width', 'image_asset_id']) as $img) {
            $w = (float) $img->width;
            $aspect = $img->asset && $img->asset->width > 0 ? $img->asset->height / $img->asset->width : 1.0;
            $items[] = $box((float) $img->x, (float) $img->y, $w + self::MARGIN, $w * $aspect + self::MARGIN);
        }

        foreach (MapLinkPosition::where('map_id', $mapId)->get(['x', 'y']) as $p) {
            $items[] = $box((float) $p->x, (float) $p->y, self::PORTAL_W + self::MARGIN, self::PORTAL_H + self::MARGIN);
        }

        return $items;
    }

    /** @param list<array{x: float, y: float, w: float, h: float, card: bool}> $items */
    private function overlaps(float $x, float $y, array $items): bool
    {
        foreach ($items as $i) {
            if ($x < $i['x'] + $i['w'] && $i['x'] < $x + self::SLOT_W && $y < $i['y'] + $i['h'] && $i['y'] < $y + self::SLOT_H) {
                return true;
            }
        }

        return false;
    }

    private function snap(float $v): float
    {
        return round($v / self::SNAP) * self::SNAP + 0.0;
    }

    private function snapUp(float $v): float
    {
        return ceil($v / self::SNAP) * self::SNAP + 0.0;
    }

    private function snapDown(float $v): float
    {
        return floor($v / self::SNAP) * self::SNAP + 0.0;
    }
}
