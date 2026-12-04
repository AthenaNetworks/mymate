<?php

namespace App\Actions\Polling;

use App\Models\Link;
use App\Models\NetworkInterface;
use App\Support\EngineLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Drop a device's interfaces that its latest full discovery no longer lists (#106). A switch that
 * renumbers its ports (an Aruba 1930 moving port 1 from ifIndex 1 to 100000) otherwise keeps both,
 * each named "1", and the link editor offers the dead one.
 *
 * Deleting an interface deletes the links drawn on it (the foreign key cascades), so a stale port
 * with a link is handled first: when exactly one live port on the device has its name, the link
 * end moves to that port and the stale one goes. Otherwise the stale port stays, link and all,
 * for someone to re-point by hand. Only call this with a complete, non-empty discovery.
 */
class PruneStaleInterfaces
{
    /**
     * @param  list<int>  $liveIfIndexes  every ifIndex the discovery returned
     * @return int interfaces deleted
     */
    public function __invoke(int $deviceId, array $liveIfIndexes): int
    {
        if ($liveIfIndexes === []) {
            return 0;
        }

        $stale = NetworkInterface::where('device_id', $deviceId)->whereNotIn('if_index', $liveIfIndexes)->get();
        if ($stale->isEmpty()) {
            return 0;
        }
        $live = NetworkInterface::where('device_id', $deviceId)->whereIn('if_index', $liveIfIndexes)->get(['id', 'name'])->groupBy('name');

        $deleted = 0;
        foreach ($stale as $old) {
            $links = Link::withoutGlobalScopes()
                ->where(fn ($q) => $q->where('a_interface_id', $old->id)->orWhere('b_interface_id', $old->id))
                ->get();
            if ($links->isNotEmpty()) {
                $twin = $live->get($old->name);
                if ($twin === null || $twin->count() !== 1 || ! $this->repoint($links, $old->id, (int) $twin->first()->id)) {
                    continue;
                }
            }
            $old->delete();
            $deleted++;
        }

        if ($deleted > 0) {
            EngineLog::info('discover: removed ports the device no longer has', ['device_id' => $deviceId, 'removed' => $deleted]);
        }

        return $deleted;
    }

    /** Move every link end on the stale port to its live twin; false (nothing changed) on a clash. */
    private function repoint($links, int $from, int $to): bool
    {
        try {
            DB::transaction(function () use ($links, $from, $to) {
                foreach ($links as $link) {
                    foreach (['a_interface_id', 'b_interface_id'] as $end) {
                        if ((int) $link->{$end} === $from) {
                            $link->{$end} = $to;
                        }
                    }
                    $link->save();
                }
            });
        } catch (UniqueConstraintViolationException) {
            return false; // the same cable is already drawn on the live port
        }

        return true;
    }
}
