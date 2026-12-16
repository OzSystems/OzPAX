<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Services\InternationalDestinationRouter;
use App\Services\PassengerBoardingEngine;
use App\Services\TrafficGraphService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Which flight a waiting passenger connects onto: an intermediate stop has
 * to meet the same rules the traffic graph plans routes by.
 */
class PassengerBoardingTest extends TestCase
{
    use RefreshDatabase;

    /** icao => [lat, lon, tier] */
    private const AIRPORTS = [
        'YSSY' => [-33.946, 151.177, 1],
        'YMML' => [-37.669, 144.841, 1],
        'YMHB' => [-42.836, 147.510, 2],
        'YMLT' => [-41.545, 147.214, 4],
        'YMAY' => [-36.068, 146.958, 5],
        'YPAD' => [-34.945, 138.531, 2],
        'YPPH' => [-31.940, 115.967, 2],
    ];

    private int $flightSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 09:00:00');

        // The traffic graph always caches on the file store; keep the
        // tests' graphs out of the real cache folder.
        config(['cache.stores.file.path' => storage_path('framework/testing/cache')]);
        Cache::store('file')->flush();

        foreach (self::AIRPORTS as $icao => [$lat, $lon, $tier]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true, 'tier' => $tier]);
        }

        config(['passengers.min_connection_flights' => 10, 'passengers.hop_min_tier' => 4, 'passengers.max_hops' => 3]);
    }

    public function test_a_connection_via_a_busy_stop_is_boarded(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YMHB', 20);

        $this->assertBoarded($this->waitingPassenger('YMHB'), 'YMML');
    }

    public function test_a_stop_below_the_hop_tier_is_never_a_connection(): void
    {
        // Strong legs both sides, but YMAY is tier 5, so the graph would
        // never route through it.
        $this->flights('YSSY', 'YMAY', 20);
        $this->flights('YMAY', 'YMHB', 20);

        $this->assertNotBoarded($this->waitingPassenger('YMHB'), 'YMAY');
    }

    public function test_the_leg_onward_from_the_stop_must_be_a_real_connection(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YMLT', 2); // flown, but not often enough to connect onto

        $this->assertNotBoarded($this->waitingPassenger('YMLT'), 'YMML');
    }

    public function test_the_leg_being_boarded_must_be_a_real_connection(): void
    {
        $this->flights('YSSY', 'YMML', 3);
        $this->flights('YMML', 'YMHB', 20);

        $this->assertNotBoarded($this->waitingPassenger('YMHB'), 'YMML');
    }

    public function test_no_connection_once_it_would_take_more_than_max_hops_flights(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YMHB', 20);

        // Two flights already: a connection now means a fourth.
        $passenger = $this->waitingPassenger('YMHB', legsTaken: 2);

        $this->assertNotBoarded($passenger, 'YMML');
    }

    public function test_the_onward_route_must_fit_in_the_flights_left(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YPAD', 20);
        $this->flights('YPAD', 'YPPH', 20);

        // One flight taken, so after this one there's one left - YMML to
        // YPPH needs two.
        $this->assertNotBoarded($this->waitingPassenger('YPPH', legsTaken: 1), 'YMML');
        $this->assertBoarded($this->waitingPassenger('YPPH'), 'YMML');
    }

    public function test_the_final_flight_is_boarded_whatever_the_route(): void
    {
        $this->flights('YSSY', 'YMAY', 1);

        $this->assertBoarded($this->waitingPassenger('YMAY', legsTaken: 2), 'YMAY');
    }

    public function test_a_connecting_route_needs_its_first_leg_to_be_a_real_connection_too(): void
    {
        $this->flights('YSSY', 'YMML', 3);
        $this->flights('YMML', 'YMHB', 20);

        $graph = app(TrafficGraphService::class);
        $graph->refresh();

        $this->assertSame(3, $graph->widestPath('YSSY', 'YMML'), 'a direct route is fine at any count');
        $this->assertSame(0, $graph->widestPath('YSSY', 'YMHB'), 'but it is too thin to connect from');
    }

    public function test_a_direct_itinerary_needs_flights_its_own_way(): void
    {
        config(['passengers.min_direct_flights' => 5]);
        $this->flights('YPAD', 'YPPH', 6); // only ever flown west

        $graph = app(TrafficGraphService::class);
        $graph->refresh();

        $this->assertArrayHasKey('YPPH', $graph->reachableDestinationsByHopCount('YPAD')[1]);
        $this->assertArrayNotHasKey('YPAD', $graph->reachableDestinationsByHopCount('YPPH')[1], 'flights the other way are no service this way');
    }

    public function test_a_direct_itinerary_needs_enough_flights(): void
    {
        config(['passengers.min_direct_flights' => 5]);
        $this->flights('YSSY', 'YMHB', 4);

        $graph = app(TrafficGraphService::class);
        $graph->refresh();

        $byHop = $graph->reachableDestinationsByHopCount('YSSY');
        $this->assertArrayNotHasKey('YMHB', $byHop[1] + $byHop[2] + $byHop[3]);
    }

    public function test_a_destination_too_thin_to_fly_direct_can_still_be_a_connection(): void
    {
        config(['passengers.min_direct_flights' => 5]);
        $this->flights('YSSY', 'YMHB', 2);
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YMHB', 20);

        $graph = app(TrafficGraphService::class);
        $graph->refresh();

        $byHop = $graph->reachableDestinationsByHopCount('YSSY');
        $this->assertArrayNotHasKey('YMHB', $byHop[1]);
        $this->assertSame(20, $byHop[2]['YMHB']);
    }

    public function test_a_connecting_leg_must_be_flown_the_passengers_way(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMHB', 'YMML', 20); // busy, but only ever flown north

        $graph = app(TrafficGraphService::class);
        $graph->refresh();

        $this->assertSame(0, $graph->widestPath('YSSY', 'YMHB'), 'no itinerary is made along it');
        $this->assertNotBoarded($this->waitingPassenger('YMHB'), 'YMML');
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

    private function waitingPassenger(string $destination, int $legsTaken = 0): Passenger
    {
        $passenger = Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => $destination, 'current_icao' => 'YSSY',
            'status' => 'waiting', 'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);

        for ($i = 0; $i < $legsTaken; $i++) {
            PassengerFlightHistory::create(['passenger_id' => $passenger->id, 'callsign' => 'OLD', 'dep' => 'YBBN', 'arr' => 'YSSY', 'departed_at' => now()->subDay(), 'landed_at' => now()->subDay()]);
        }

        return $passenger;
    }

    private function assertBoarded(Passenger $passenger, string $arr): void
    {
        $session = $this->lockBoarding($arr);
        $this->assertSame($session->id, $passenger->fresh()->boarded_flight_session_id, "should board YSSY->{$arr}");
    }

    private function assertNotBoarded(Passenger $passenger, string $arr): void
    {
        $this->lockBoarding($arr);
        $this->assertSame('waiting', $passenger->fresh()->status, "should not board YSSY->{$arr}");
    }

    private function lockBoarding(string $arr): FlightSession
    {
        app(TrafficGraphService::class)->refresh();

        $session = FlightSession::create([
            'cid' => 1234567, 'callsign' => 'QFA'.random_int(100, 999), 'logon_time' => now(), 'dep' => 'YSSY', 'arr' => $arr,
            'aircraft_icao' => 'B738', 'lat' => -33.946, 'lon' => 151.177, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);

        $locked = app(PassengerBoardingEngine::class)->maybeLockBoarding(
            $session, (object) ['deptime' => '0000'], 10, 'YSSY', $arr, new InternationalDestinationRouter, [], now()
        );
        $this->assertTrue($locked);

        return $session;
    }
}
