<?php

namespace App\Models;

use App\Support\Visibility;
use Database\Factories\MapFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A topology map. Nestable via `parent_map_id` (town -> region);
 * devices are placed on it (with per-map coordinates) through `device_map_positions`.
 */
class Map extends Model
{
    /** @use HasFactory<MapFactory> */
    use HasFactory;

    /** Restricted operators (GitHub #28) only see the maps they're granted (and their sub-maps). */
    protected static function booted(): void
    {
        static::addGlobalScope('visibility', function (Builder $query): void {
            if ($user = Visibility::restrictedUser()) {
                $query->whereIn($query->getModel()->getTable().'.id', $user->visibleMapIds());
            }
        });

        // Don't strand a background image on disk when its map goes (GitHub #37).
        static::deleted(function (Map $map): void {
            if ($map->background_path) {
                Storage::disk('local')->delete($map->background_path);
            }
        });
    }

    protected $fillable = ['name', 'parent_map_id', 'is_default', 'position', 'node_x', 'node_y', 'leaflet_enabled', 'ping_interval'];

    protected $casts = [
        'is_default' => 'boolean',
        'position' => 'integer',
        'node_x' => 'float',
        'node_y' => 'float',
        'leaflet_enabled' => 'boolean',
        'ping_interval' => 'integer', // per-map up/down ping cadence override (s); null = global
        'background_width' => 'integer',
        'background_height' => 'integer',
        'background_x' => 'float',
        'background_y' => 'float',
        'background_scale' => 'float',
        'background_opacity' => 'float',
        'background_tile' => 'boolean',
    ];

    /**
     * The background image's placement for the canvas, or null when the map has none (GitHub #37).
     * No path or storage detail leaves the server - the client builds the image URL from the map
     * id (or the share token) plus `version`, which changes on every upload.
     *
     * @return array{version:string, mime:string, width:int, height:int, x:float, y:float, scale:float, opacity:float, tile:bool}|null
     */
    public function backgroundMeta(): ?array
    {
        if (! $this->background_path) {
            return null;
        }

        return [
            'version' => (string) $this->background_version,
            'mime' => (string) $this->background_mime,
            'width' => (int) $this->background_width,
            'height' => (int) $this->background_height,
            'x' => (float) $this->background_x,
            'y' => (float) $this->background_y,
            'scale' => (float) $this->background_scale,
            'opacity' => (float) $this->background_opacity,
            'tile' => (bool) $this->background_tile,
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_map_id');
    }

    /** @return HasMany<Map, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_map_id');
    }

    public function positions(): HasMany
    {
        return $this->hasMany(DeviceMapPosition::class);
    }

    /** Manual (device-less) links drawn on this map between its child-map nodes. */
    public function mapLinks(): HasMany
    {
        return $this->hasMany(MapLink::class);
    }

    /** Free-text notes / labels placed on this map. */
    public function mapNotes(): HasMany
    {
        return $this->hasMany(MapNote::class);
    }

    /** Library images placed on this map (GitHub #53). */
    public function mapImages(): HasMany
    {
        return $this->hasMany(MapImage::class);
    }

    /** Public read-only wallboard links for this map (GitHub #15). */
    public function shares(): HasMany
    {
        return $this->hasMany(MapShare::class);
    }

    public function devices(): BelongsToMany
    {
        return $this->belongsToMany(Device::class, 'device_map_positions')->withPivot('x', 'y');
    }

    /** The default map new devices join (the flagged one, else the oldest). */
    /**
     * The given map ids plus every sub-map below them, walking the whole tree unscoped (so resolving
     * a grant never recurses through the visibility scope). Granting a region includes its towns.
     *
     * @param  array<int|string>  $ids
     * @return list<int>
     */
    public static function withDescendants(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $childrenOf = [];
        foreach (self::withoutGlobalScopes()->get(['id', 'parent_map_id']) as $m) {
            $childrenOf[$m->parent_map_id][] = $m->id;
        }

        $out = [];
        $seen = [];
        $stack = $ids;
        while ($stack !== []) {
            $id = (int) array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $id;
            foreach ($childrenOf[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $out;
    }

    public static function default(): ?self
    {
        return static::where('is_default', true)->first() ?? static::orderBy('id')->first();
    }
}
