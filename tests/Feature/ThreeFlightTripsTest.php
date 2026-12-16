<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Services\InternationalDestinationRouter;
use App\Services\ItineraryViability;
use App\Services\PassengerBoardingEngine;
use App\Services\PassengerOptions;
use App\Services\TrafficGraphService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Trips of up to three flights (two stops): found only through stops that each get closer to the destination,
 * shown with every route, and boarded by the fewest flights still needed, then the likeliest.
 */
class ThreeFlightTripsTest extends TestCase
{
    use RefreshDatabase;

    /** icao => [lat, lon, tier] */
    private const AIRPORTS = [
        'YPPH' => [-31.940, 115.967, 1],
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
            'passengers.max_hops' => 3,
            'passengers.hop_distribution' => [1 => 0.85, 2 => 0.10, 3 => 0.05],
            'passengers.min_connection_flights' => 10,
            'passengers.min_direct_flights' => 5,
            'passengers.hop_min_tier' => 4,
            'passengers.expiry_days' => 7,
        ]);
    }

    public function test_a_trip_can_take_three_flights(): void
    {
        // YPPH -> YBAS -> YMML -> YMAY, each stop closer to Albury than the airport before
        $this->flights('YPPH', 'YBAS', 20);
        $this->flights('YBAS', 'YMML', 20);
        $this->flights('YMML', 'YMAY', 20);

        $byHop = $this->graph()->reachableDestinationsByHopCount('YPPH');
        $this->assertArrayNotHasKey('YMAY', $byHop[2]);
        $this->assertArrayHasKey('YMAY', $byHop[3]);

        config(['passengers.max_hops' => 2]);
        $this->assertSame(0, $this->graph()->widestPath('YPPH', 'YMAY'));
    }

    public function test_every_stop_must_be_closer_to_the_destination_than_the_one_before(): void
    {
        // YPPH -> YMML -> YSSY -> YMAY: Sydney is closer to Albury than Perth, but farther than Melbourne, so boarding
        // would never take it from Melbourne
        $this->flights('YPPH', 'YMML', 20);
        $this->flights('YMML', 'YSSY', 20);
        $this->flights('YSSY', 'YMAY', 20);

        $graph = $this->graph();
        $this->assertSame(0, $graph->widestPath('YPPH', 'YMAY'));
        $this->assertArrayNotHasKey('YMAY', $graph->reachableDestinationsByHopCount('YPPH')[3]);
    }

    public function test_a_flight_needing_one_stop_beats_a_likelier_one_needing_two(): void
    {
        // One stop: YPPH -> YMML -> YMAY, the last leg only just flown enough (about 71%)
        $this->flights('YPPH', 'YMML', 20);
        $this->flights('YMML', 'YMAY', 10);
        // Two stops: YPPH -> YBAS -> YSSY -> YMAY, every leg busy (nearly 100%)
        $this->flights('YPPH', 'YBAS', 100);
        $this->flights('YBAS', 'YSSY', 100);
        $this->flights('YSSY', 'YMAY', 100);

        $passenger = $this->waitingPassenger('YPPH', 'YMAY');
        $toMelbourne = $this->onGround('YPPH', 'YMML');
        $this->lockBoarding('YPPH', 'YBAS');

        $this->assertSame('waiting', $passenger->fresh()->status);
        $group = BoardingDecision::latest('id')->first()->groupFor('YMAY', 0);
        $this->assertSame('connection', $group['reason']);
        $this->assertSame('YMML', $group['pick_arr']);
        $this->assertStringContainsString('then a direct flight on to YMAY', $group['detail']);
        $this->assertSame(1, collect($group['scores'])->firstWhere('session_id', $toMelbourne->id)['flights']);
        $this->assertSame(2, collect($group['scores'])->where('session_id', '!=', $toMelbourne->id)->first()['flights']);
    }

    public function test_between_two_stop_routes_the_likelier_wins(): void
    {
        // Both stops need another after them (neither flies straight to YMAY), then on via Melbourne
        $this->flights('YPPH', 'YBAS', 20);
        $this->flights('YPPH', 'YSSY', 20);
        $this->flights('YBAS', 'YMML', 10); // about 71% x 71% on from Alice Springs
        $this->flights('YSSY', 'YMML', 60); // about 100% x 71% on from Sydney
        $this->flights('YMML', 'YMAY', 10);

        $passenger = $this->waitingPassenger('YPPH', 'YMAY');
        $this->onGround('YPPH', 'YSSY');
        $this->lockBoarding('YPPH', 'YBAS');

        $this->assertSame('waiting', $passenger->fresh()->status);
        $group = BoardingDecision::latest('id')->first()->groupFor('YMAY', 0);
        $this->assertSame('YSSY', $group['pick_arr']);
        $this->assertStringContainsString('via another stop: 71% likely', $group['detail']);
    }

    public function test_a_connection_is_only_taken_if_it_beats_waiting_for_a_direct_flight(): void
    {
        $this->flights('YPPH', 'YMAY', 30); // about 98% a direct flight turns up
        $this->flights('YPPH', 'YMML', 20);
        $this->flights('YMML', 'YMAY', 12); // about 78%

        $passenger = $this->waitingPassenger('YPPH', 'YMAY');
        $this->lockBoarding('YPPH', 'YMML');

        $this->assertSame('waiting', $passenger->fresh()->status);
        $group = BoardingDecision::latest('id')->first()->groupFor('YMAY', 0);
        $this->assertSame('holds_for_direct', $group['reason']);
        $this->assertStringContainsString('beats the best connection', $group['detail']);
    }

    public function test_options_and_the_report_show_two_stop_routes(): void
    {
        $this->flights('YPPH', 'YBAS', 20);
        $this->flights('YBAS', 'YMML', 20);
        $this->flights('YMML', 'YMAY', 20);
        $this->graph();
        $this->waitingPassenger('YPPH', 'YMAY');

        $options = app(PassengerOptions::class)->assess('YPPH', 'YMAY', 0);
        $this->assertSame('YBAS', $options['vias'][0]['icao']);
        $this->assertFalse($options['vias'][0]['direct_onward']);
        $this->assertSame('YMML', $options['vias'][0]['then'][0]['icao']);
        // 20 flights a leg is about 92% each, so about 77% for all three
        $this->assertSame(77.3, $options['vias'][0]['then'][0]['chance']);

        $report = app(ItineraryViability::class)->report();
        $this->assertSame(['two_stops' => 1], $report['reasons']);
        $this->assertSame(['YPPH', 'YBAS', 'YMML', 'YMAY'], $report['routes']['two_stops']['top'][0]['route']);
        $this->assertSame(0, $report['routes']['connection']['trips']);
    }

    private function graph(): TrafficGraphService
    {
        $graph = app(TrafficGraphService::class);
        $graph->refresh();

        return $graph;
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

    private function waitingPassenger(string $at, string $destination): Passenger
    {
        return Passenger::create([
            'origin_icao' => $at, 'destination_icao' => $destination, 'current_icao' => $at,
            'status' => 'waiting', 'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
    }

    private function onGround(string $dep, string $arr): FlightSession
    {
        [$lat, $lon] = self::AIRPORTS[$dep];

        return FlightSession::create([
            'cid' => random_int(1000000, 1999999), 'callsign' => 'VOZ'.random_int(100, 999), 'logon_time' => now(), 'dep' => $dep, 'arr' => $arr,
            'aircraft_icao' => 'B738', 'lat' => $lat, 'lon' => $lon, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);
    }

    private function lockBoarding(string $dep, string $arr): FlightSession
    {
        $this->graph();
        $session = $this->onGround($dep, $arr);

        $locked = app(PassengerBoardingEngine::class)->maybeLockBoarding(
            $session, (object) ['deptime' => '0000'], 10, $dep, $arr, new InternationalDestinationRouter, [], now()
        );
        $this->assertTrue($locked);

        return $session;
    }
}
