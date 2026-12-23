<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\FlightSession;
use App\Models\InternationalDestination;
use App\Models\Passenger;
use App\Models\User;
use App\Services\ItineraryViability;
use App\Services\TrafficGraphService;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The console's viability report: every itinerary under way judged against today's rules, and new ones the
 * generator shouldn't have made flagged.
 */
class ItineraryViabilityTest extends TestCase
{
    use RefreshDatabase;

    /** icao => [lat, lon, tier] */
    private const AIRPORTS = [
        'YPPH' => [-31.940, 115.967, 1],
        'YBRM' => [-17.949, 122.228, 3],
        'YPDN' => [-12.415, 130.877, 2],
        'YBAS' => [-23.807, 133.902, 3],
        'YSSY' => [-33.946, 151.177, 1],
        'YMML' => [-37.669, 144.841, 1],
        'YMAY' => [-36.068, 146.958, 5],
    ];

    private int $flightSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 09:00:00');

        config(['cache.stores.file.path' => storage_path('framework/testing/cache')]);
        Cache::store('file')->flush();

        foreach (self::AIRPORTS as $icao => [$lat, $lon, $tier]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true, 'tier' => $tier]);
        }

        config([
            'passengers.max_hops' => 2,
            'passengers.min_connection_flights' => 10,
            'passengers.min_direct_flights' => 5,
            'passengers.hop_min_tier' => 4,
        ]);

        $this->flights('YMML', 'YSSY', 20);
        $this->flights('YPPH', 'YPDN', 20);
        $this->flights('YPDN', 'YBAS', 20);
        $this->flights('YSSY', 'YPPH', 2);
        $this->flights('YPPH', 'YSSY', 30);
    }

    public function test_each_itinerary_is_judged_against_todays_rules(): void
    {
        $this->passenger('YMML', 'YSSY');                       // direct, 20 their way
        $this->passenger('YPPH', 'YBAS');                       // via YPDN
        $this->passenger('YSSY', 'YPPH');                       // 2 their way, 30 the other
        $this->passenger('YBRM', 'YMAY');                       // nothing at all
        $this->passenger('YMAY', 'YPPH', generatedHoursAgo: 30); // nothing either, but old
        $this->boarded('YMML', 'YSSY', 'YSSY');                 // on their last flight

        $report = app(ItineraryViability::class)->report();

        $this->assertSame(6, $report['total']);
        $this->assertSame(['viable' => 3, 'at_risk' => 1, 'not_viable' => 2], $report['verdicts']);
        $this->assertSame(50.0, $report['share']['viable']);
        $this->assertSame(['direct' => 1, 'connection' => 1, 'final_flight' => 1, 'thin_direct' => 1, 'no_route' => 2], $report['reasons']);

        $thin = collect($report['failing_pairs'])->firstWhere('from', 'YSSY');
        $this->assertSame(['destination' => 'YPPH', 'direct' => 2, 'other_way' => 30], array_intersect_key($thin, array_flip(['destination', 'direct', 'other_way'])));

        // Only the one made in the last couple of hours is new; the generator would make none of the three
        $this->assertSame(1, $report['recent_failures']);
        $this->assertSame(3, $report['generator_disagrees']);
        $this->assertSame(2, $report['generator_disagrees_recent']);
    }

    public function test_a_boarded_passenger_is_judged_from_where_their_flight_lands(): void
    {
        // Flying YPPH -> YPDN to get to YBAS: the second flight is flown, so they can get there
        $this->boarded('YPPH', 'YPDN', 'YBAS');
        // Flying YMML -> YSSY for YMAY: nothing goes on from YSSY to YMAY
        $this->boarded('YMML', 'YSSY', 'YMAY');

        $report = app(ItineraryViability::class)->report();

        $this->assertSame(['viable' => 1, 'at_risk' => 0, 'not_viable' => 1], $report['verdicts']);
        $this->assertSame(['direct' => 1, 'out_of_flights' => 1], $report['reasons']);
        $this->assertSame('YSSY', $report['failing_pairs'][0]['from']);
    }

    public function test_the_generator_only_routes_through_stops_boarding_would_use(): void
    {
        // YMML -> YSSY -> YBAS: both legs busy, but Sydney is farther from Alice Springs than Melbourne, so never boarded
        $this->flights('YSSY', 'YBAS', 20);
        // YPPH -> WADD -> YPDN: Bali is closer to Darwin, but it's international, so never a stop
        Airport::create(['icao' => 'WADD', 'name' => 'WADD', 'lat' => -8.748, 'lon' => 115.167, 'is_vatpac' => false, 'tier' => 2]);
        Airport::whereIn('icao', ['YPPH', 'YPDN'])->update(['is_international_gateway' => true]);
        InternationalDestination::create(['icao' => 'WADD']);
        $this->flights('YPPH', 'WADD', 20);
        $this->flights('WADD', 'YPDN', 20);

        $graph = app(TrafficGraphService::class);
        $graph->refresh();
        $reachable = fn (string $from) => array_merge(...array_map('array_keys', $graph->reachableDestinationsByHopCount($from)));

        $this->assertNotContains('YBAS', $reachable('YMML'));
        $this->assertSame(0, $graph->widestPath('YMML', 'YBAS'));
        $this->assertContains('YBAS', $reachable('YPPH')); // via Darwin, which is closer
        $this->assertSame(20, $graph->widestPath('YPPH', 'YPDN')); // the direct flights, not via Bali
        $this->assertFalse($graph->isHopEligible('WADD'));

        // The report can't route it, and the generator wouldn't make it either
        $this->passenger('YMML', 'YBAS');
        $this->assertSame(1, app(ItineraryViability::class)->report()['generator_disagrees']);
    }

    public function test_waiting_passengers_are_counted_by_days_until_stranded(): void
    {
        config(['passengers.expiry_days' => 7]);

        $this->passenger('YMML', 'YSSY')->update(['expires_at' => now()->addHours(5)]);   // under a day, can get there
        $this->passenger('YBRM', 'YMAY')->update(['expires_at' => now()->addHours(20)]);  // under a day, can't
        $this->passenger('YBRM', 'YMAY')->update(['expires_at' => now()->addHours(30)]);  // 1-2 days, can't
        $this->passenger('YMML', 'YSSY')->update(['expires_at' => now()->subMinute()]);   // overdue
        $this->passenger('YMML', 'YSSY');                                                 // 7 days: the last bucket
        $this->boarded('YMML', 'YSSY', 'YSSY');                                           // boarded: not counted

        $report = app(ItineraryViability::class)->report();
        $none = ['viable' => 0, 'at_risk' => 0, 'not_viable' => 0];

        $this->assertSame(['viable' => 1, 'at_risk' => 0, 'not_viable' => 0], $report['countdown']['overdue']);
        $this->assertSame(['viable' => 1, 'at_risk' => 0, 'not_viable' => 1], $report['countdown'][0]);
        $this->assertSame(['viable' => 0, 'at_risk' => 0, 'not_viable' => 1], $report['countdown'][1]);
        $this->assertSame($none, $report['countdown'][2]);
        $this->assertSame(['viable' => 1, 'at_risk' => 0, 'not_viable' => 0], $report['countdown'][6]);
        $this->assertSame('6+ days', $report['countdown_labels'][6]);

        $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/viability')
            ->assertOk()->assertSee('Days until stranded')->assertSee('Under 1 day')->assertSee('Due at the next hourly check')
            ->assertSee('Top routes running out of time');

        // Top routes only for the first three days, by verdict
        $this->assertSame([0, 1, 2], array_keys($report['countdown_routes']));
        $this->assertSame([['from' => 'YMML', 'destination' => 'YSSY', 'passengers' => 1]], $report['countdown_routes'][0]['viable']);
        $this->assertSame([['from' => 'YBRM', 'destination' => 'YMAY', 'passengers' => 1]], $report['countdown_routes'][1]['not_viable']);
        $this->assertSame([], $report['countdown_routes'][2]['viable']);
    }

    public function test_a_countdown_route_opens_a_random_passenger_with_that_long_left_on_the_map(): void
    {
        $soon = $this->passenger('YBRM', 'YMAY');
        $soon->update(['expires_at' => now()->addHours(5)]);
        $this->passenger('YBRM', 'YMAY')->update(['expires_at' => now()->addHours(30)]);

        $this->get('/console/viability/passenger?from=YBRM&to=YMAY&days=0')->assertRedirect('/auth/sso/login');

        $user = $this->user([Access::VIEW_REPORTS]);
        $this->actingAs($user)->get('/console/viability/passenger?from=YBRM&to=YMAY&days=0')
            ->assertRedirect(route('live')."#passenger={$soon->id}&options");
        $this->actingAs($user)->get('/console/viability/passenger?from=YBRM&to=YMAY&days=2')->assertNotFound();
        $this->actingAs($user)->get('/console/viability/passenger?from=YBRM&to=YMAY')->assertSessionHasErrors('days');
    }

    public function test_the_report_page_is_behind_the_console_attribute(): void
    {
        $this->passenger('YBRM', 'YMAY');

        $this->get('/console/viability')->assertRedirect('/auth/sso/login');
        $this->actingAs($this->user([]))->get('/console/viability')->assertForbidden();
        $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/viability')
            ->assertOk()
            ->assertSee('Itinerary viability')
            ->assertSee('YBRM → YMAY')
            ->assertSee('queue:restart');
    }

    public function test_the_report_page_copes_with_no_passengers(): void
    {
        $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/viability')
            ->assertOk()
            ->assertSee('No passengers are waiting or boarded.');
    }

    private function user(array $attributes): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => ['Member'], 'attributes' => $attributes,
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }

    private function flights(string $a, string $b, int $count): void
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $seq = ++$this->flightSeq;
            $at = now()->subDays(1 + $seq % 40)->subMinutes($seq);
            $rows[] = ['cid' => 1000000 + $seq, 'callsign' => "TST{$seq}", 'dep' => $a, 'arr' => $b, 'logon_time' => $at, 'departed_at' => $at, 'landed_at' => $at->copy()->addHour(), 'created_at' => now(), 'updated_at' => now()];
        }

        DB::table('flights')->insert($rows);
    }

    private function passenger(string $at, string $destination, int $generatedHoursAgo = 0): Passenger
    {
        return Passenger::create([
            'origin_icao' => $at, 'destination_icao' => $destination, 'current_icao' => $at,
            'status' => 'waiting', 'generated_at' => now()->subHours($generatedHoursAgo),
            'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
    }

    private function boarded(string $dep, string $arr, string $destination): Passenger
    {
        [$lat, $lon] = self::AIRPORTS[$dep];

        $session = FlightSession::create([
            'cid' => 1234567, 'callsign' => 'QFA'.random_int(100, 999), 'logon_time' => now(), 'dep' => $dep, 'arr' => $arr,
            'aircraft_icao' => 'B738', 'lat' => $lat, 'lon' => $lon, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);

        $passenger = $this->passenger($dep, $destination, generatedHoursAgo: 5);
        $passenger->update(['status' => 'boarded', 'boarded_flight_session_id' => $session->id]);

        return $passenger;
    }
}
