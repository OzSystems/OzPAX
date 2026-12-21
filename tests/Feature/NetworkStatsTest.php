<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Passenger;
use App\Services\NetworkStats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NetworkStatsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A Tuesday
        Carbon::setTestNow('2026-12-22 10:00:00');
        CarbonImmutable::setTestNow('2026-12-22 10:00:00');

        Airport::create(['icao' => 'YSSY', 'name' => 'Sydney', 'lat' => -33.946, 'lon' => 151.177, 'is_vatpac' => true, 'tier' => 1]);
        Airport::create(['icao' => 'YMML', 'name' => 'Melbourne', 'lat' => -37.669, 'lon' => 144.841, 'is_vatpac' => true, 'tier' => 1]);
    }

    public function test_weeks_run_monday_0000z_to_sunday_2359z_and_the_month_is_the_calendar_month(): void
    {
        $p = NetworkStats::periods();

        $this->assertSame('2026-12-21 00:00:00', $p['week']['from']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-28 00:00:00', $p['week']['to']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-14 00:00:00', $p['last-week']['from']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-21 00:00:00', $p['last-week']['to']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 00:00:00', $p['month']['from']->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 00:00:00', $p['month']['to']->format('Y-m-d H:i:s'));
        $this->assertSame('December', $p['month']['label']);
    }

    public function test_totals_count_each_period_by_when_flights_landed(): void
    {
        $this->flight(111, '2026-12-21 00:30', 60, pax: 10, delivered: 6);   // this week, just after Monday 0000Z
        $this->flight(111, '2026-12-20 23:50', 90, pax: 5, delivered: 5);    // last week, Sunday 2350Z
        $this->flight(222, '2026-12-02 12:00', 45, pax: 0, delivered: 0);    // earlier this month
        $this->flight(222, '2026-11-30 12:00', 45, pax: 7, delivered: 7);    // last month

        $p = $this->periods();

        $this->assertSame(['flights' => 1, 'pilots' => 1, 'passengers' => 10, 'delivered' => 6, 'minutes' => 60], array_intersect_key($p['week']['totals'], array_flip(['flights', 'pilots', 'passengers', 'delivered', 'minutes'])));
        $this->assertSame(1, $p['last-week']['totals']['flights']);
        $this->assertSame(5, $p['last-week']['totals']['passengers']);
        $this->assertSame(3, $p['month']['totals']['flights']);
        $this->assertSame(2, $p['month']['totals']['pilots']);
        $this->assertSame(15, $p['month']['totals']['passengers']);
        $this->assertEqualsWithDelta(379, $p['week']['totals']['distance_nm'], 5, 'YSSY-YMML');
    }

    public function test_the_leaderboards_show_the_top_three_by_flights_passengers_and_time(): void
    {
        foreach ([[1, 3, 10, 30], [2, 2, 50, 200], [3, 1, 5, 400], [4, 1, 0, 20]] as [$cid, $flights, $pax, $minutes]) {
            for ($i = 0; $i < $flights; $i++) {
                $this->flight($cid, '2026-12-21 12:00', intdiv($minutes, $flights), pax: $i === 0 ? $pax : 0, delivered: 0);
            }
        }

        $leaders = $this->periods()['week']['leaders'];

        $this->assertSame([1, 2, 3], array_column($leaders['flights'], 'cid'), 'pilot 3 beats 4 on a tie for more time in the air');
        $this->assertSame([3, 2, 1], array_column($leaders['flights'], 'value'));
        $this->assertSame([2, 1, 3], array_column($leaders['passengers'], 'cid'));
        $this->assertSame([3, 2, 1], array_column($leaders['minutes'], 'cid'));
        $this->assertSame('CID 1', $leaders['flights'][0]['name'], 'a pilot OzSystems has no name for');
    }

    public function test_the_page_shows_the_chosen_period_and_all_three_totals(): void
    {
        $this->flight(555, '2026-12-21 12:00', 60, pax: 12, delivered: 12);
        $this->flight(666, '2026-12-15 12:00', 60, pax: 3, delivered: 3);

        $this->get('/stats')->assertOk()
            ->assertSeeInOrder(['Top pilots', 'This week', 'CID 555', '12 pax'])
            ->assertSee('Last week')->assertSee('December')->assertDontSee('CID 666');

        $this->get('/stats?period=last-week')->assertOk()->assertSeeInOrder(['Top pilots', 'Last week', 'CID 666']);
        $this->get('/stats?period=nonsense')->assertOk()->assertSee('CID 555');
    }

    private function periods(): array
    {
        $periods = NetworkStats::periods();

        foreach ($periods as &$p) {
            $p += app(NetworkStats::class)->for($p['from'], $p['to']);
        }

        return $periods;
    }

    private function flight(int $cid, string $landed, int $minutes, int $pax, int $delivered): void
    {
        $landedAt = Carbon::parse($landed);
        $seq = ++$this->seq;
        $id = DB::table('flights')->insertGetId([
            'cid' => $cid, 'callsign' => "TST{$seq}", 'dep' => 'YSSY', 'arr' => 'YMML',
            'logon_time' => $landedAt->copy()->subMinutes($minutes + 10), 'departed_at' => $landedAt->copy()->subMinutes($minutes), 'landed_at' => $landedAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        for ($i = 0; $i < $pax; $i++) {
            $passenger = Passenger::create([
                'origin_icao' => 'YSSY', 'destination_icao' => $i < $delivered ? 'YMML' : 'YPPH', 'current_icao' => 'YMML', 'status' => 'waiting',
                'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
            ]);
            DB::table('passenger_flight_history')->insert([
                'passenger_id' => $passenger->id, 'flight_id' => $id, 'callsign' => "TST{$seq}", 'dep' => 'YSSY', 'arr' => 'YMML',
                'departed_at' => $landedAt->copy()->subMinutes($minutes), 'landed_at' => $landedAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
