<?php

namespace App\Support;

use App\Models\Device;
use App\Models\Map;
use App\Models\Site;
use Illuminate\Http\Request;

/**
 * What the Availability and Outages pages are looking at, other than everything: a site, a map or
 * a device (`?view=site:12`, `map:4`, `device:34`). A device brings everything below it, unless
 * `only=1`. `site:none` is the devices with no site, which the Sites list opens.
 *
 * Every id it gives was read through the Device visibility scope. A map or device this viewer
 * can't see is a 404; sites are refused (403) to a restricted operator, as a site covers devices
 * beyond their maps.
 */
final class ViewPlace
{
    private const PATTERN = '/^(?:site:none|(?:site|map|device):[1-9]\d{0,17})$/D';

    /** @param  ?int  $id  null for `site:none` */
    private function __construct(
        public readonly string $type,
        public readonly ?int $id,
        public readonly string $name,
        public readonly bool $only,
        public readonly Site|Map|Device|null $model,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'view' => ['sometimes', 'nullable', 'string', 'regex:'.self::PATTERN],
            'only' => ['sometimes', 'boolean'],
        ];
    }

    public static function fromRequest(Request $request): ?self
    {
        $v = $request->validate(self::rules());

        return self::find($v['view'] ?? null, (bool) ($v['only'] ?? false));
    }

    /** The place a (validated) `view` names, or null for everything. */
    public static function find(?string $view, bool $only = false): ?self
    {
        if ($view === null || $view === '') {
            return null;
        }
        [$type, $id] = explode(':', $view, 2);
        if ($type === 'site') {
            abort_if(Visibility::restrictedUser() !== null, 403, 'Your account is limited to the maps you have been granted.');
            if ($id === 'none') {
                return new self('site', null, 'No site', false, null);
            }
        }
        $model = match ($type) {
            'site' => Site::query()->findOrFail((int) $id),
            'map' => Map::query()->findOrFail((int) $id),
            default => Device::query()->findOrFail((int) $id),
        };
        $name = $model instanceof Device && trim((string) $model->alias) !== '' ? trim((string) $model->alias) : (string) $model->name;

        return new self($type, (int) $id, $name, $type === 'device' && $only, $model);
    }

    public function key(): string
    {
        return $this->type.':'.($this->id ?? 'none');
    }

    /**
     * The devices here that this viewer can see.
     *
     * @param  bool  $submaps  for a map: with the devices on the maps under it
     * @return list<int>
     */
    public function deviceIds(bool $submaps = true): array
    {
        $ints = fn ($ids): array => $ids->map(fn ($id) => (int) $id)->all();

        return match (true) {
            $this->type === 'site' => $ints(Device::query()->where('site_id', $this->id)->orderBy('id')->pluck('id')),
            $this->type === 'map' => $ints(Device::query()
                ->whereHas('mapPositions', fn ($p) => $p->whereIn('map_id', MapTree::withDescendants((int) $this->id, $submaps)))
                ->orderBy('id')->pluck('id')),
            $this->only => [(int) $this->id],
            default => DeviceHierarchy::below((int) $this->id),
        };
    }

    /** @return array{type: string, id: ?int, name: string, only: bool} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'name' => $this->name, 'only' => $this->only];
    }
}
