<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Outage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hiding long-term down devices on the Outages page: outages down for the whole range that
 * started more than a day (or `long_down_after`) ago leave the list and the lanes, and a count
 * says how many devices that was.
 */
class OutageLongDownTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'America/Chicago';

    private Outage $dead;

    private Outage $fresh;

    private Outage $recent;

    private Outage $recovered;

    protected function setUp(): void
    {
        parent::setUp();
        // The 24h range is 2026-11-16 19:00Z to 2026-11-17 19:00Z; now is 18:30Z.
        $this->travelTo(CarbonImmutable::parse('2026-11-17 18:30:00', 'UTC'));
    }

    private function down(string $name, string $startedUtc, ?string $endedUtc = null): Outage
    {
        $device = Device::factory()->create(['name' => $name, 'device_type' => DeviceType::Router]);
        $start = CarbonImmutable::parse($startedUtc, 'UTC');
        $end = $endedUtc !== null ? CarbonImmutable::parse($endedUtc, 'UTC') : null;

        return Outage::factory()->for($device)->create([
            'started_at' => $start,
            'ended_at' => $end,
            'duration_s' => $end?->getTimestamp() - $start->getTimestamp(),
        ]);
    }

    private function fleet(): void
    {
        $this->dead = $this->down('dead', '2026-11-01 00:00:00');                              // down for weeks
        $this->fresh = $this->down('fresh', '2026-11-17 10:00:00');                            // went down today
        $this->recent = $this->down('recent', '2026-11-17 17:00:00');                          // down 90 minutes
        $this->recovered = $this->down('recovered', '2026-11-10 00:00:00', '2026-11-17 12:00:00'); // came back in the range
    }

    /** @return list<int> */
    private function listed(string $query): array
    {
        return collect($this->getJson('/api/outages?tz='.urlencode(self::TZ).'&'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    }

    private function sorted(Outage ...$outages): array
    {
        return collect($outages)->pluck('id')->sort()->values()->all();
    }

    public function test_the_list_hides_or_shows_only_outages_down_the_whole_range_for_over_a_day(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $this->assertSame($this->sorted($this->dead, $this->fresh, $this->recent), $this->listed('range=24h'));
        $this->assertSame($this->sorted($this->fresh, $this->recent), $this->listed('range=24h&long_down=hide'));
        $this->assertSame($this->sorted($this->dead), $this->listed('range=24h&long_down=only'));

        // On the last hour, "fresh" and "recent" were down all along too, but they're under a day old...
        $this->assertSame($this->sorted($this->fresh, $this->recent), $this->listed('range=1h&long_down=hide'));
        // ...until the age is set lower: two hours hides "fresh" (8.5 hours) but not "recent" (90 minutes).
        $this->assertSame($this->sorted($this->recent), $this->listed('range=1h&long_down=hide&long_down_after=7200'));

        // A lane's stretch (from / to) still honours it, read against the range.
        $q = 'from='.urlencode('2026-11-17T10:00:00Z').'&to='.urlencode('2026-11-17T11:00:00Z').'&overlap=1';
        $this->assertSame($this->sorted($this->fresh, $this->recovered), $this->listed("range=24h&long_down=hide&{$q}"));

        // Without a range (the nav badge) there's nothing to measure against: nothing is hidden.
        $this->assertContains($this->dead->id, $this->listed('state=open&long_down=hide'));
    }

    public function test_the_count_says_how_many_devices_are_hidden(): void
    {
        $this->actingAsUser();
        $this->fleet();
        $count = fn (string $q) => $this->getJson('/api/outages/long-down?tz='.urlencode(self::TZ).'&'.$q)->assertOk()->json('data.devices');

        $this->assertSame(1, $count('range=24h'));
        $this->assertSame(2, $count('range=1h&long_down_after=7200'));
        $this->assertSame(0, $count('range=24h&device_types[]=ap'));
        $this->getJson('/api/outages/long-down')->assertUnprocessable();
    }

    public function test_lanes_leave_hidden_devices_out_of_their_counts_and_sizes(): void
    {
        $this->actingAsUser();
        $this->fleet();
        $lane = fn (string $q) => $this->getJson('/api/outages/lanes?tz='.urlencode(self::TZ).'&range=24h&group_by=type&'.$q)->assertOk()->json('data.lanes.0');

        $all = $lane('');
        $this->assertSame([4, 4, 3], [$all['devices'], $all['size'], $all['peak']]);

        $hidden = $lane('long_down=hide');
        $this->assertSame([3, 3, 2], [$hidden['devices'], $hidden['size'], $hidden['peak']]);

        $only = $lane('long_down=only');
        $this->assertSame([1, 1], [$only['devices'], $only['size']]);
    }

    public function test_it_rejects_an_unknown_mode(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/outages?range=24h&long_down=forever')->assertUnprocessable();
        $this->getJson('/api/outages?range=24h&long_down_after=-5')->assertUnprocessable();
    }
}
