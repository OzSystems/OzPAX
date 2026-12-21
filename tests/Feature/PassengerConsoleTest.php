<?php

namespace Tests\Feature;

use App\Jobs\GeneratePassengerItineraries;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\FlightSession;
use App\Models\InternationalDestination;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Models\User;
use App\Services\InternationalDestinationRouter;
use App\Services\PassengerBoardingEngine;
use App\Services\PassengerNamePool;
use App\Services\PassengerOptions;
use App\Services\TrafficGraphService;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Connections that leave only one flight to go, the decision console's records and who can read them, and
 * generation never moving a full airport's share of passengers onto the quiet ones.
 */
class PassengerConsoleTest extends TestCase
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
            'passengers.hop_distribution' => [1 => 0.9, 2 => 0.1],
            'passengers.min_connection_flights' => 10,
            'passengers.hop_min_tier' => 4,
        ]);
    }

    public function test_no_connection_that_needs_two_more_flights(): void
    {
        // YPPH -> YBRM -> YPDN -> YBAS: three flights, more than max_hops
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YPDN', 20);
        $this->flights('YPDN', 'YBAS', 20);

        $passenger = $this->waitingPassenger('YPPH', 'YBAS');
        $this->lockBoarding('YPPH', 'YBRM');

        $this->assertSame('waiting', $passenger->fresh()->status);
        $group = BoardingDecision::latest('id')->first()->groupFor('YBAS', 0);
        $this->assertSame('no_onward_route', $group['reason']);
        $this->assertStringContainsString('direct flight on to YBAS', $group['detail']);
    }

    public function test_a_connection_with_a_direct_flight_onward_is_boarded(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 20);

        $passenger = $this->waitingPassenger('YPPH', 'YBAS');
        $session = $this->lockBoarding('YPPH', 'YBRM');

        $this->assertSame($session->id, $passenger->fresh()->boarded_flight_session_id);
    }

    public function test_a_connection_waiting_72_hours_competes_with_direct_passengers_for_seats(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 20);
        mt_srand(1);

        // A full flight's worth flying straight to YBRM (150 seats, AircraftType::FALLBACK_MAX_PAX)
        for ($i = 0; $i < 150; $i++) {
            $this->waitingPassenger('YPPH', 'YBRM');
        }

        $longWait = $this->waitingPassenger('YPPH', 'YBAS');
        $longWait->update(['last_movement_at' => now()->subHours(80)]);
        $shortWait = $this->waitingPassenger('YPPH', 'YBAS');
        $shortWait->update(['last_movement_at' => now()->subHours(10)]);

        $session = $this->lockBoarding('YPPH', 'YBRM');

        $this->assertSame($session->id, $longWait->fresh()->boarded_flight_session_id);
        $this->assertSame('waiting', $shortWait->fresh()->status);
        $this->assertSame(150, Passenger::where('boarded_flight_session_id', $session->id)->count());
        $this->assertSame(2, BoardingDecision::latest('id')->first()->wanted_connection);
    }

    public function test_after_one_flight_only_a_flight_to_the_destination_is_boarded(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 20);

        $passenger = $this->waitingPassenger('YPPH', 'YBAS', legsTaken: 1);
        $this->lockBoarding('YPPH', 'YBRM');

        $this->assertSame('waiting', $passenger->fresh()->status);
        $this->assertSame('out_of_flights', BoardingDecision::latest('id')->first()->groupFor('YBAS', 1)['reason']);
    }

    public function test_a_passenger_never_flies_back_to_where_they_connected_from(): void
    {
        // YSSY -> YMML -> YBRM is a real route, and YMML -> YSSY is busy
        $this->flights('YSSY', 'YMML', 50);
        $this->flights('YMML', 'YSSY', 50);
        $this->flights('YMML', 'YBRM', 20);
        $this->flights('YSSY', 'YBRM', 20);

        // Out of flights at max_hops 2: only YBRM itself will do
        $atMelbourne = $this->waitingPassenger('YMML', 'YBRM', legsTaken: 1);
        $this->lockBoarding('YMML', 'YSSY');
        $this->assertSame('waiting', $atMelbourne->fresh()->status);
        $this->assertSame('out_of_flights', BoardingDecision::latest('id')->first()->groupFor('YBRM', 1)['reason']);

        // Even with flights to spare, YSSY is farther from YBRM than YMML, so never a connection
        config(['passengers.max_hops' => 3]);
        $this->lockBoarding('YMML', 'YSSY');
        $this->assertSame('waiting', $atMelbourne->fresh()->status);
        $this->assertSame('all_farther', BoardingDecision::latest('id')->first()->groupFor('YBRM', 1)['reason']);
    }

    public function test_each_lock_is_recorded_with_its_groups_and_who_boarded(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 20);

        $direct = $this->waitingPassenger('YPPH', 'YBRM');
        $connecting = $this->waitingPassenger('YPPH', 'YBAS');
        $stays = $this->waitingPassenger('YPPH', 'YSSY');
        $session = $this->lockBoarding('YPPH', 'YBRM');

        $decision = BoardingDecision::sole();
        $this->assertSame($session->id, $decision->flight_session_id);
        $this->assertSame(3, $decision->waiting);
        $this->assertSame(2, $decision->boarded);
        $this->assertSame('direct', $decision->groupFor('YBRM', 0)['reason']);
        $this->assertSame('connection', $decision->groupFor('YBAS', 0)['reason']);
        $this->assertSame('none', $decision->groupFor('YSSY', 0)['outcome']);

        $this->assertEqualsCanonicalizing(
            [$direct->id, $connecting->id],
            PassengerEvent::where('boarding_decision_id', $decision->id)->where('type', PassengerEvent::BOARDED)->pluck('passenger_id')->all()
        );
        $this->assertSame('waiting', $stays->fresh()->status);
    }

    public function test_a_disconnect_is_recorded_against_each_passenger(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $passenger = $this->waitingPassenger('YPPH', 'YBRM');
        $session = $this->lockBoarding('YPPH', 'YBRM');

        app(PassengerBoardingEngine::class)->handleDisconnect($session);

        $this->assertSame('waiting', $passenger->fresh()->status);
        $this->assertSame(1, PassengerEvent::where('passenger_id', $passenger->id)->where('type', PassengerEvent::RETURNED)->count());
    }

    public function test_the_console_needs_the_ozpax_attribute(): void
    {
        $passenger = $this->waitingPassenger('YPPH', 'YBAS');

        $this->get('/console')->assertRedirect('/auth/sso/login');
        $this->actingAs($this->user([]))->get('/console')->assertForbidden();
        $this->actingAs($this->user([]))->get("/console/passengers/{$passenger->id}")->assertForbidden();
        $this->actingAs($this->user([Access::VIEW_DECISIONS]))->get('/console')->assertOk()->assertSee('Passenger decisions');
    }

    public function test_a_passengers_timeline_shows_why_they_passed_on_a_flight(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YPDN', 20);
        $this->flights('YPDN', 'YBAS', 20);

        $passenger = $this->waitingPassenger('YPPH', 'YBAS');
        Carbon::setTestNow(now()->addMinutes(5));
        $session = $this->lockBoarding('YPPH', 'YBRM');
        $decision = BoardingDecision::sole();

        $this->actingAs($this->user([Access::VIEW_DECISIONS]))
            ->get("/console/passengers/{$passenger->id}")
            ->assertOk()
            ->assertSee("Passed on {$session->callsign} YPPH → YBRM")
            ->assertSee('direct flight on to YBAS');

        $this->actingAs($this->user([Access::VIEW_DECISIONS]))
            ->get("/console/decisions/{$decision->id}")
            ->assertOk()
            ->assertSee($session->callsign);
    }

    public function test_a_flights_page_lists_only_the_passengers_it_mattered_to(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 20);

        $this->waitingPassenger('YPPH', 'YBRM');
        $this->waitingPassenger('YPPH', 'YBAS');
        $elsewhere = $this->waitingPassenger('YPPH', 'YSSY');
        $session = $this->lockBoarding('YPPH', 'YBRM');
        $decision = BoardingDecision::sole();

        $page = $this->actingAs($this->user([Access::VIEW_DECISIONS]))
            ->get("/console/decisions/{$decision->id}?passenger={$elsewhere->id}")
            ->assertOk()
            ->assertSee("Who weighed {$session->callsign}");

        $content = $page->getContent();
        $weighed = substr($content, strpos($content, 'Who weighed'), strpos($content, 'Everyone else') - strpos($content, 'Who weighed'));

        $this->assertStringContainsString('YBAS', $weighed);
        $this->assertStringNotContainsString('YSSY and YPPH are both Tier 1', $weighed, 'a passenger this flight never mattered to');
        $page->assertSee('1 more passengers')->assertSee('Holding out for a direct flight');
        $page->assertSee('going to YSSY', false);
    }

    public function test_developers_see_every_option_a_passenger_has(): void
    {
        $this->flights('YPPH', 'YBAS', 3); // flown direct, rarely
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 15);
        $this->flights('YPPH', 'YSSY', 20); // farther from YBAS than YPPH, so not a stop
        app(TrafficGraphService::class)->refresh();

        $passenger = $this->waitingPassenger('YPPH', 'YBAS');
        $developer = User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => ['Member'], 'attributes' => [Access::EXPLORE_PASSENGERS],
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);

        $this->actingAs($developer)->getJson("/flights/live/passengers/{$passenger->id}/options")->assertOk()
            ->assertJsonPath('direct.flights', 3)
            ->assertJsonPath('connections_blocked', null)
            ->assertJsonPath('vias.0.icao', 'YBRM')
            ->assertJsonPath('vias.0.flights_after', 1)
            ->assertJsonPath('vias.0.onward_chance', 84.7)
            ->assertJsonPath('vias.0.chance', 77.7)
            ->assertJsonPath('direct.chance', 31.3)
            ->assertJsonPath('vias.0.first_leg', 20)
            ->assertJsonPath('vias.0.second_leg', 15)
            ->assertJsonPath('min_connection_flights', 10)
            ->assertJsonCount(1, 'vias')
            ->assertJsonPath('ruled_out.farther', 1);

        $this->actingAs($developer)->getJson('/flights/live/airports/YPPH/random-passenger?destination=YBAS')
            ->assertOk()->assertJsonPath('id', $passenger->id);
        $this->actingAs($developer)->getJson("/flights/live/passengers/{$passenger->id}")
            ->assertJsonPath('options_url', route('live.passengers.options', $passenger));

        // Not for anyone else
        $this->actingAs($this->user([Access::VIEW_DECISIONS]))->getJson("/flights/live/passengers/{$passenger->id}/options")->assertForbidden();
        $this->actingAs($this->user([]))->getJson('/flights/live/airports/YPPH/random-passenger')->assertForbidden();
        $this->actingAs($this->user([]))->getJson("/flights/live/passengers/{$passenger->id}")->assertJsonPath('options_url', null);
    }

    public function test_a_passenger_holding_out_for_a_direct_flight_has_no_connections(): void
    {
        $this->flights('YPPH', 'YBAS', 45);
        $this->flights('YPPH', 'YBRM', 20);
        $this->flights('YBRM', 'YBAS', 15);
        app(TrafficGraphService::class)->refresh();

        $passenger = $this->waitingPassenger('YPPH', 'YBAS');
        $options = app(PassengerOptions::class)->for($passenger);

        $this->assertStringContainsString('waits for a direct flight', $options['connections_blocked']);
        $this->assertSame([], $options['vias']);
    }

    public function test_the_direct_option_counts_only_flights_the_passengers_way(): void
    {
        $this->flights('YPPH', 'YBAS', 2);
        $this->flights('YBAS', 'YPPH', 7);
        app(TrafficGraphService::class)->refresh();

        $options = app(PassengerOptions::class)->for($this->waitingPassenger('YPPH', 'YBAS'));

        $this->assertSame(2, $options['direct']['flights']);
        $this->assertSame(7, $options['direct']['other_way']);
    }

    public function test_the_live_map_offers_the_console_only_to_those_who_can_open_it(): void
    {
        $passenger = $this->waitingPassenger('YPPH', 'YBAS');

        $this->getJson("/flights/live/passengers/{$passenger->id}")->assertOk()->assertJsonPath('console_url', null)
            ->assertJsonPath('coords.YBAS', [133.902, -23.807]);

        $this->actingAs($this->user([Access::VIEW_DECISIONS]))
            ->getJson("/flights/live/passengers/{$passenger->id}")
            ->assertJsonPath('console_url', route('console.passenger', $passenger));
    }

    public function test_a_full_airport_does_not_push_its_draws_onto_quiet_airports(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMAY', 'YMML', 20);

        Airport::where('icao', 'YSSY')->update(['movements_8w' => 1000]);
        Airport::where('icao', 'YMAY')->update(['movements_8w' => 1]);
        Airport::whereNotIn('icao', ['YSSY', 'YMAY'])->update(['movements_8w' => 0]);

        config([
            'passengers.tier_caps' => [1 => 0, 2 => 1000, 3 => 500, 4 => 100, 5 => 50],
            'passengers.daily_generation_target' => 200,
        ]);

        app(GeneratePassengerItineraries::class)->handle(app(TrafficGraphService::class), app(PassengerNamePool::class));

        // YSSY is full, and YMAY's weight is 1 in 40,000 of the draws - it used to receive all 200 (capped at 50).
        $this->assertSame(0, Passenger::where('origin_icao', 'YSSY')->count());
        $this->assertLessThanOrEqual(2, Passenger::where('origin_icao', 'YMAY')->count());
    }

    public function test_passengers_board_once_the_aircraft_pushes_back(): void
    {
        $this->flights('YPPH', 'YBRM', 20);
        $passenger = $this->waitingPassenger('YPPH', 'YBRM');
        app(TrafficGraphService::class)->refresh();

        $session = FlightSession::create([
            'cid' => 1234567, 'callsign' => 'QFA770', 'logon_time' => now(), 'dep' => 'YPPH', 'arr' => 'YBRM',
            'aircraft_icao' => 'B738', 'lat' => -31.940, 'lon' => 115.967, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);
        // No filed time near now, so only moving can close the doors
        $lock = fn (int $groundspeed) => app(PassengerBoardingEngine::class)->maybeLockBoarding(
            $session, (object) ['deptime' => '0000'], $groundspeed, 'YPPH', 'YBRM', new InternationalDestinationRouter, [], now()
        );

        // Parked: a knot or two of jitter, or exactly 3, isn't moving
        $this->assertFalse($lock(2));
        $this->assertFalse($lock(3));
        $this->assertSame('waiting', $passenger->fresh()->status);

        // Pushing back at 4 kt: doors close and they're on board
        $this->assertTrue($lock(4));
        $this->assertSame('boarded', $passenger->fresh()->status);
    }

    public function test_a_flight_leaving_an_international_airport_decides_nothing(): void
    {
        Airport::create(['icao' => 'WSSS', 'name' => 'Singapore', 'lat' => 1.359, 'lon' => 103.989, 'is_vatpac' => false, 'tier' => 1]);
        InternationalDestination::create(['icao' => 'WSSS']);

        $session = FlightSession::create([
            'cid' => 1234567, 'callsign' => 'BAW15', 'logon_time' => now(), 'dep' => 'WSSS', 'arr' => 'YSSY',
            'aircraft_icao' => 'A388', 'lat' => 1.359, 'lon' => 103.989, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);

        // Doors still close, but there's no manifest to decide and nothing for the console
        $this->assertTrue(app(PassengerBoardingEngine::class)->maybeLockBoarding(
            $session, (object) ['deptime' => '0000'], 10, 'WSSS', 'YSSY', new InternationalDestinationRouter, [], now()
        ));
        $this->assertSame(0, BoardingDecision::count());
    }

    public function test_boarding_locks_are_badged_and_filterable_by_where_they_fly(): void
    {
        InternationalDestination::create(['icao' => 'WSSS']);
        InternationalDestination::create(['icao' => 'PHNL']);

        foreach ([['JST406', 'YSSY', 'YBCG'], ['QFA1', 'YSSY', 'WSSS'], ['QFA104', 'PHNL', 'YSSY'], ['FJI362', 'WSSS', 'PHNL']] as [$callsign, $dep, $arr]) {
            BoardingDecision::create([
                'callsign' => $callsign, 'dep' => $dep, 'arr' => $arr, 'aircraft_icao' => 'A320',
                'candidates' => [], 'groups' => [], 'decided_at' => now(),
            ]);
        }

        $console = $this->actingAs($this->user([Access::VIEW_DECISIONS]));

        $console->get('/console')->assertOk()
            ->assertSeeInOrder(['JST406', 'Domestic'])->assertSeeInOrder(['QFA1', 'Outbound'])
            ->assertSeeInOrder(['QFA104', 'Inbound'])->assertSeeInOrder(['FJI362', 'Overseas']);
        $console->get('/console?kind=domestic')->assertSee('JST406')->assertDontSee('QFA104')->assertDontSee('FJI362')->assertDontSee('>QFA1<', false);
        $console->get('/console?kind=outbound')->assertSee('QFA1')->assertDontSee('JST406')->assertDontSee('QFA104');
        $console->get('/console?kind=international')->assertSee('QFA104')->assertSee('FJI362')->assertDontSee('JST406');
    }

    public function test_the_live_map_counts_itineraries_generated_in_the_last_day_by_where_they_are(): void
    {
        $this->waitingPassenger('YPPH', 'YBAS');                     // waiting to start
        $this->waitingPassenger('YBRM', 'YBAS', legsTaken: 1);       // at a stop
        $this->waitingPassenger('YPPH', 'YBAS')->update(['status' => 'boarded']);
        $this->waitingPassenger('YPPH', 'YBAS')->update(['status' => 'completed']);
        $this->waitingPassenger('YPPH', 'YBAS')->update(['status' => 'stranded']);
        $this->waitingPassenger('YPPH', 'YBAS')->update(['generated_at' => now()->subHours(30)]); // too long ago

        $this->getJson('/flights/live/itinerary-stats')->assertOk()->assertExactJson([
            'hours' => 24, 'generated' => 5, 'completed' => 1, 'at_stop' => 1, 'on_flight' => 1,
            'not_started' => 1, 'stranded' => 1, 'cancelled' => 0,
        ]);

        // Over 7 days: the one from 30 hours ago too, and one cancelled 3 days ago; 8 days ago is too long
        $this->waitingPassenger('YPPH', 'YBAS')->update(['status' => 'cancelled', 'generated_at' => now()->subDays(3)]);
        $this->waitingPassenger('YPPH', 'YBAS')->update(['generated_at' => now()->subDays(8)]);

        $week = $this->getJson('/flights/live/itinerary-stats?hours=168')->assertOk();
        $week->assertJson(['hours' => 168, 'generated' => 7, 'not_started' => 2, 'stranded' => 1, 'cancelled' => 1]);

        $this->getJson('/flights/live/itinerary-stats?hours=5')->assertJson(['hours' => 24, 'generated' => 5]); // only 24 hours or 7 days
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

    private function waitingPassenger(string $at, string $destination, int $legsTaken = 0): Passenger
    {
        $passenger = Passenger::create([
            'origin_icao' => $at, 'destination_icao' => $destination, 'current_icao' => $at,
            'status' => 'waiting', 'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);

        for ($i = 0; $i < $legsTaken; $i++) {
            PassengerFlightHistory::create(['passenger_id' => $passenger->id, 'callsign' => 'OLD', 'dep' => 'YSSY', 'arr' => $at, 'departed_at' => now()->subDay(), 'landed_at' => now()->subDay()]);
        }

        return $passenger;
    }

    private function lockBoarding(string $dep, string $arr): FlightSession
    {
        app(TrafficGraphService::class)->refresh();
        [$lat, $lon] = self::AIRPORTS[$dep];

        $session = FlightSession::create([
            'cid' => 1234567, 'callsign' => 'QFA'.random_int(100, 999), 'logon_time' => now(), 'dep' => $dep, 'arr' => $arr,
            'aircraft_icao' => 'B738', 'lat' => $lat, 'lon' => $lon, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);

        $locked = app(PassengerBoardingEngine::class)->maybeLockBoarding(
            $session, (object) ['deptime' => '0000'], 10, $dep, $arr, new InternationalDestinationRouter, [], now()
        );
        $this->assertTrue($locked);

        return $session;
    }
}
