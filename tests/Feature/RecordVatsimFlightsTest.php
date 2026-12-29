<?php

namespace Tests\Feature;

use App\Jobs\RecordVatsimFlights;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Services\VatsimClient;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecordVatsimFlightsTest extends TestCase
{
    use RefreshDatabase;

    private const AIRPORTS = [
        'YSSY' => [-33.946, 151.177],
        'YMML' => [-37.669, 144.841],
        'YBBN' => [-27.384, 153.117],
    ];

    /** @var array<int, object> the pilots the next poll sees */
    private array $pilots = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-08 09:00:00');

        foreach (self::AIRPORTS as $icao => [$lat, $lon]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true]);
        }
        AircraftType::create(['icao_type' => 'B738', 'name' => 'Boeing 737-800', 'max_pax' => 189, 'is_estimate' => false]);

        $test = $this;
        $this->app->instance(VatsimClient::class, new class($test) extends VatsimClient
        {
            public function __construct(private RecordVatsimFlightsTest $test) {}

            public function getPilots(): array
            {
                return $this->test->currentPilots();
            }
        });
    }

    public function currentPilots(): array
    {
        return $this->pilots;
    }

    /** One poll, a minute after the last, with the pilot where given. */
    private function poll(string $at, int $groundspeed, string $dep = 'YSSY', string $arr = 'YMML', string $logon = '2026-12-08 08:00:00', string $deptime = '0000'): void
    {
        [$lat, $lon] = self::AIRPORTS[$at];
        $this->pilots = [(object) [
            'cid' => 1234567, 'callsign' => 'QFA401', 'logon_time' => $logon,
            'latitude' => $lat, 'longitude' => $lon, 'altitude' => $groundspeed > 0 ? 5000 : 20,
            'groundspeed' => $groundspeed, 'heading' => 180,
            'flight_plan' => (object) ['departure' => $dep, 'arrival' => $arr, 'aircraft_short' => 'B738', 'deptime' => $deptime],
        ]];

        app()->call([new RecordVatsimFlights, 'handle']);
        Carbon::setTestNow(now()->addMinute());
    }

    /** Taxis in, then stands still until the passengers are off. */
    private function park(string $at, string $dep = 'YSSY', string $arr = 'YMML', string $logon = '2026-12-08 08:00:00'): void
    {
        foreach (range(0, 3) as $_) {
            $this->poll($at, 0, $dep, $arr, $logon);
        }
    }

    /** A poll with the pilot off the network, a minute after the last. */
    private function offline(int $minutes = 1): void
    {
        foreach (range(1, $minutes) as $_) {
            $this->pilots = [];
            app()->call([new RecordVatsimFlights, 'handle']);
            Carbon::setTestNow(now()->addMinute());
        }
    }

    /** Takes off from Sydney with a passenger for Melbourne on board, and is a few minutes into the flight. */
    private function airborneWithPassenger(): Passenger
    {
        $this->poll('YSSY', 0);
        $passenger = Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => 'YMML', 'current_icao' => 'YSSY', 'status' => 'boarded',
            'boarded_flight_session_id' => FlightSession::sole()->id, 'generated_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        $this->poll('YSSY', 150);
        $this->poll('YSSY', 300);

        return $passenger;
    }

    private function grace(): int
    {
        return (int) config('passengers.reconnect_grace_minutes');
    }

    public function test_a_pilot_who_reconnects_within_the_grace_period_carries_on_with_their_passengers(): void
    {
        $passenger = $this->airborneWithPassenger();

        $this->offline($this->grace() - 1);
        $this->poll('YSSY', 300, logon: '2026-12-08 09:07:00'); // back, a new connection

        $session = FlightSession::sole();
        $this->assertSame('2026-12-08 09:07:00', $session->logon_time->toDateTimeString());
        $this->assertNotNull($session->departed_at);
        $this->assertSame(['boarded', $session->id], [$passenger->fresh()->status, $passenger->fresh()->boarded_flight_session_id]);
        $this->assertSame(PassengerEvent::RECONNECTED, PassengerEvent::sole()->type);

        // The flight still counts, and they get there
        Carbon::setTestNow(now()->addMinutes(75));
        $this->poll('YMML', 20, logon: '2026-12-08 09:07:00');
        $this->park('YMML', logon: '2026-12-08 09:07:00');
        $this->assertSame(1, Flight::count());
        $this->assertSame('completed', $passenger->fresh()->status);
    }

    public function test_each_disconnect_gets_its_own_grace_period(): void
    {
        $passenger = $this->airborneWithPassenger();

        $this->offline($this->grace() - 1);
        $this->poll('YSSY', 300, logon: '2026-12-08 09:07:00');
        $this->offline($this->grace() - 1);
        $this->poll('YSSY', 300, logon: '2026-12-08 09:12:00');

        $this->assertSame(FlightSession::sole()->id, $passenger->fresh()->boarded_flight_session_id);
        $this->assertSame(2, PassengerEvent::where('type', PassengerEvent::RECONNECTED)->count());
    }

    public function test_after_the_grace_period_off_the_network_the_passengers_go_back(): void
    {
        $passenger = $this->airborneWithPassenger();

        $this->offline($this->grace() + 1);
        $this->assertSame(0, FlightSession::count());
        $this->assertSame(['waiting', 'YSSY'], [$passenger->fresh()->status, $passenger->fresh()->current_icao]);

        // Too late: a new flight, which never saw its takeoff
        $this->poll('YSSY', 300, logon: '2026-12-08 09:10:00');
        $this->assertNull(FlightSession::sole()->departed_at);
        $this->assertSame('waiting', $passenger->fresh()->status);
    }

    public function test_reconnecting_for_a_different_flight_does_not_carry_the_passengers(): void
    {
        $passenger = $this->airborneWithPassenger();

        $this->offline(2);
        $this->poll('YMML', 0, dep: 'YMML', arr: 'YSSY', logon: '2026-12-08 09:05:00');

        $this->assertSame(2, FlightSession::count()); // the old one waits out its grace period
        $this->offline($this->grace());
        $this->assertSame('waiting', $passenger->fresh()->status);
    }

    public function test_a_flight_seen_from_takeoff_to_landing_is_recorded(): void
    {
        $this->poll('YSSY', 0);
        $this->poll('YSSY', 150); // takeoff, at the filed departure
        Carbon::setTestNow(now()->addMinutes(80));
        $this->poll('YMML', 20); // down at the filed arrival
        $this->assertSame(0, Flight::count());
        $this->park('YMML');

        $flight = Flight::sole();
        $this->assertSame(['YSSY', 'YMML'], [$flight->dep, $flight->arr]);
        $this->assertSame(81, (int) $flight->departed_at->diffInMinutes($flight->landed_at));
    }

    /** Down in Melbourne at taxi speed, with the passenger still on board. */
    private function landedWithPassenger(): Passenger
    {
        $passenger = $this->airborneWithPassenger();
        Carbon::setTestNow(now()->addHour());
        $this->poll('YMML', 20);

        return $passenger;
    }

    public function test_passengers_stay_on_board_until_the_aircraft_has_been_still_for_three_minutes(): void
    {
        $passenger = $this->landedWithPassenger();
        $touchdown = now()->subMinute();
        $this->assertSame('Taxiing in', $this->label());

        // On the map at the airport it landed at
        $this->getJson('/flights/live/flights')->assertJsonPath('features.0.properties.landed_icao', 'YMML')->assertJsonPath('features.0.properties.manifest_count', 1);

        // Holding short for two minutes, then moving again, starts the three minutes over
        foreach ([0, 0, 0, 15, 0, 0, 0] as $speed) {
            $this->poll('YMML', $speed);
        }
        $this->assertSame('boarded', $passenger->fresh()->status);
        $this->assertSame(0, Flight::count());

        $this->poll('YMML', 0);
        $this->assertSame(['completed', 'YMML'], [$passenger->fresh()->status, $passenger->fresh()->current_icao]);
        $this->assertSame('Arrived', $this->label());
        // Landed when it touched down, not when it parked
        $this->assertTrue(Flight::sole()->landed_at->equalTo($touchdown));
    }

    public function test_a_pilot_who_leaves_after_landing_still_got_their_passengers_there(): void
    {
        $passenger = $this->landedWithPassenger();
        $this->offline($this->grace() - 1);
        $this->assertSame('boarded', $passenger->fresh()->status);

        $this->offline(3);
        $this->assertSame(['completed', 'YMML'], [$passenger->fresh()->status, $passenger->fresh()->current_icao]);
        $this->assertSame(1, Flight::count());
        $this->assertSame(0, FlightSession::count());
    }

    public function test_reconnecting_while_taxiing_in_carries_on_taxiing(): void
    {
        $passenger = $this->landedWithPassenger();
        $this->offline(2);
        $this->poll('YMML', 15, logon: '2026-12-08 10:10:00');
        $this->assertSame(['Taxiing in', 'boarded'], [$this->label(), $passenger->fresh()->status]);

        $this->park('YMML', logon: '2026-12-08 10:10:00');
        $this->assertSame('completed', $passenger->fresh()->status);
    }

    public function test_the_next_plan_filed_while_taxiing_in_waits_until_the_passengers_are_off(): void
    {
        $passenger = $this->landedWithPassenger();
        $this->poll('YMML', 15, 'YMML', 'YBBN');
        $this->assertSame(['YSSY', 'YMML', 'Taxiing in'], [FlightSession::sole()->dep, FlightSession::sole()->arr, $this->label()]);

        $this->park('YMML', 'YMML', 'YBBN');
        $this->assertSame('completed', $passenger->fresh()->status);
        $this->assertSame(['YMML', 'YBBN', 'Boarding'], [FlightSession::sole()->dep, FlightSession::sole()->arr, $this->label()]);
    }

    public function test_taking_off_again_without_parking_ends_the_flight_and_starts_the_next(): void
    {
        $passenger = $this->landedWithPassenger();
        $this->poll('YMML', 150, 'YMML', 'YBBN');

        $this->assertSame('completed', $passenger->fresh()->status);
        $this->assertSame('YMML', Flight::sole()->arr);
        $this->assertSame('airborne', FlightSession::sole()->status);
        $this->assertNotNull(FlightSession::sole()->departed_at);
    }

    private function label(): string
    {
        $session = FlightSession::sole();

        return $session->stateLabel(Airport::firstWhere('icao', $session->arr));
    }

    public function test_a_flight_whose_destination_changes_in_the_air_is_diverting_until_it_changes_back(): void
    {
        $this->airborneWithPassenger();
        $this->assertSame('In the air at 5,000 ft', $this->label());

        $this->poll('YSSY', 300, arr: 'YBBN');
        $this->assertSame('Diverting', $this->label());
        $this->poll('YSSY', 300, arr: 'YBBN');
        $this->assertSame('YMML', FlightSession::sole()->diverted_from);

        // Lost the connection on the way: still diverting
        $this->offline(2);
        $this->poll('YSSY', 300, arr: 'YBBN', logon: '2026-12-08 09:07:00');
        $this->assertSame('Diverting', $this->label());

        $this->poll('YSSY', 300, logon: '2026-12-08 09:07:00');
        $this->assertSame('In the air at 5,000 ft', $this->label());
    }

    public function test_a_diverted_flight_has_arrived_at_its_diversion_airport_until_it_refiles(): void
    {
        $passenger = $this->airborneWithPassenger();
        $this->poll('YSSY', 300, arr: 'YBBN');
        Carbon::setTestNow(now()->addHour());
        $this->poll('YBBN', 20, arr: 'YBBN');
        $this->assertSame('Taxiing in', $this->label());
        $this->park('YBBN', arr: 'YBBN');

        $this->assertSame('Arrived at Diversion Airport', $this->label());
        $this->assertSame('YBBN', Flight::sole()->arr);
        $this->assertSame(['waiting', 'YBBN'], [$passenger->fresh()->status, $passenger->fresh()->current_icao]);

        $this->poll('YBBN', 0, arr: 'YBBN');
        $this->assertSame('Arrived at Diversion Airport', $this->label());

        $this->poll('YBBN', 0, dep: 'YBBN', arr: 'YMML');
        $this->assertSame('Boarding', $this->label());
        $this->assertSame(1, Flight::count());
    }

    public function test_landing_elsewhere_without_refiling_is_a_diversion_too(): void
    {
        $this->airborneWithPassenger();
        Carbon::setTestNow(now()->addHour());
        $this->poll('YBBN', 20);
        $this->park('YBBN');
        $this->assertSame('YBBN', Flight::sole()->arr);
        $this->assertSame('Arrived at Diversion Airport', $this->label());

        // Off again on the old plan: neither a diversion nor another flight
        $this->poll('YBBN', 150);
        $this->assertSame('In the air at 5,000 ft', $this->label());
        $this->assertSame(1, Flight::count());
    }

    public function test_an_ordinary_landing_and_the_next_plan_filed_early_are_not_diversions(): void
    {
        $this->airborneWithPassenger();
        $this->poll('YSSY', 300, dep: 'YMML', arr: 'YBBN');
        $this->assertSame('In the air at 5,000 ft', $this->label());

        $this->poll('YSSY', 300);
        Carbon::setTestNow(now()->addHour());
        $this->poll('YMML', 20);
        $this->park('YMML');
        $this->assertSame('Arrived', $this->label());
    }

    public function test_coming_back_to_the_departure_without_refiling_can_board_again(): void
    {
        $this->airborneWithPassenger();
        $this->poll('YSSY', 20);
        $this->park('YSSY');
        $this->assertSame('Boarding', $this->label());
        $this->assertNull(FlightSession::sole()->diverted_from);
        $this->assertTrue(FlightSession::sole()->connected_on_ground);
    }

    public function test_a_parked_flight_boards_at_the_time_the_poll_gave(): void
    {
        $this->poll('YSSY', 0); // no departure time filed
        $this->assertSame([], Cache::get(RecordVatsimFlights::BOARDING_TIMES_KEY));

        $this->poll('YSSY', 0, deptime: '0930');
        $boards = Carbon::parse(Cache::get(RecordVatsimFlights::BOARDING_TIMES_KEY)[FlightSession::sole()->id]);
        $this->assertSame('2026-12-08 09:20', $boards->format('Y-m-d H:i'));

        Carbon::setTestNow($boards->copy()->subMinute());
        $this->poll('YSSY', 0, deptime: '0930');
        $this->assertNull(FlightSession::sole()->boarding_locked_at);

        $this->poll('YSSY', 0, deptime: '0930');
        $this->assertNotNull(FlightSession::sole()->boarding_locked_at);
        $this->assertSame([], Cache::get(RecordVatsimFlights::BOARDING_TIMES_KEY));
    }

    public function test_circuits_flown_after_landing_without_refiling_are_not_flights(): void
    {
        $this->poll('YSSY', 0);
        $this->poll('YSSY', 150);
        Carbon::setTestNow(now()->addMinutes(80));
        $this->poll('YMML', 20);
        $this->park('YMML');
        $this->assertSame(1, Flight::count());

        // Still filed YSSY -> YMML, taking off from and landing back at Melbourne
        foreach (range(1, 3) as $circuit) {
            $this->poll('YMML', 0);
            $this->poll('YMML', 120);
            // Long enough that Sydney to Melbourne would not be impossibly fast: only the takeoff check stops it
            Carbon::setTestNow(now()->addMinutes(40));
            $this->poll('YMML', 20);
        }
        $this->park('YMML');

        $this->assertSame(1, Flight::count());
    }

    public function test_a_flight_faster_than_any_aircraft_is_not_recorded(): void
    {
        // Takes off from Sydney and is down in Melbourne a minute later (slewed, or reconnected there)
        $this->poll('YSSY', 0);
        $this->poll('YSSY', 150);
        $this->poll('YMML', 20);
        $this->park('YMML');

        $this->assertSame(0, Flight::count());
    }

    public function test_flights_recorded_before_the_fix_are_cleaned_up_but_never_those_with_passengers(): void
    {
        $flight = fn (string $callsign, int $minutes) => Flight::create([
            'cid' => 1234567, 'callsign' => $callsign, 'dep' => 'YSSY', 'arr' => 'YMML', 'aircraft_icao' => 'B738',
            'logon_time' => now()->subHours(3), 'departed_at' => now()->subMinutes($minutes), 'landed_at' => now(),
        ]);
        $real = $flight('QFA401', 80);
        $bogus = $flight('QFA402', 3);
        $carried = $flight('QFA403', 2);
        PassengerFlightHistory::create([
            'passenger_id' => 1, 'flight_id' => $carried->id, 'callsign' => 'QFA403', 'dep' => 'YSSY', 'arr' => 'YMML', 'landed_at' => now(),
        ]);

        $this->artisan('flights:remove-implausible', ['--dry-run' => true])
            ->expectsOutputToContain('Would remove 1 of 2 implausible flights; 1 kept for carrying passengers.')->assertSuccessful();
        $this->assertSame(3, Flight::count());

        $this->artisan('flights:remove-implausible')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$real->id, $carried->id], Flight::pluck('id')->all());
        $this->assertNull(Flight::find($bogus->id));
    }

    /** The callsigns the live map shows. */
    private function onTheMap(): array
    {
        return collect($this->getJson('/flights/live/flights')->assertOk()->json('features'))->pluck('properties.callsign')->sort()->values()->all();
    }

    public function test_a_pilot_who_left_the_network_is_off_the_map_at_once_but_keeps_their_passengers(): void
    {
        $passenger = $this->airborneWithPassenger();
        $this->assertSame(['QFA401'], $this->onTheMap());

        $this->offline();

        $this->assertSame([], $this->onTheMap());
        $this->assertSame([], $this->getJson('/flights/live/airports')->assertOk()->json('features'));
        $this->assertSame('boarded', $passenger->fresh()->status);

        $this->poll('YSSY', 300, logon: '2026-12-08 09:04:00');

        $this->assertSame(['QFA401'], $this->onTheMap());
        $this->assertSame('boarded', $passenger->fresh()->status);
    }

    public function test_a_pilot_who_refiles_outside_australia_is_off_the_map(): void
    {
        $this->poll('YSSY', 300);
        $this->poll('YSSY', 300, dep: 'EGLL', arr: 'KJFK');

        $this->assertSame([], $this->onTheMap());
    }

    public function test_one_pilot_who_can_not_be_read_does_not_stop_the_others(): void
    {
        $this->poll('YSSY', 300);
        $good = $this->pilots[0];
        $bad = clone $good;
        $bad->cid = 7654321;
        $bad->callsign = 'BAD1';
        $bad->logon_time = 'not a time';
        $good->latitude = -35.5;
        $this->pilots = [$bad, $good];

        app()->call([new RecordVatsimFlights, 'handle']);

        $this->assertSame(['QFA401'], $this->onTheMap());
        $this->assertEquals(-35.5, FlightSession::sole()->lat);
    }

    public function test_a_poll_nobody_could_be_recorded_in_fails_and_leaves_the_map_as_it_was(): void
    {
        $this->poll('YSSY', 300);
        $this->pilots[0]->logon_time = 'not a time';

        try {
            app()->call([new RecordVatsimFlights, 'handle']);
            $this->fail('An empty poll was taken as good');
        } catch (InvalidFormatException) {
        }

        $this->assertSame(['QFA401'], $this->onTheMap());
    }

    public function test_the_map_is_told_when_the_positions_are_from(): void
    {
        $this->poll('YSSY', 300);
        $this->pilots[0]->last_updated = '2026-12-08T09:00:40.1234567Z';
        app()->call([new RecordVatsimFlights, 'handle']);

        $this->getJson('/flights/live/flights')->assertOk()
            ->assertHeader('X-Served-At', (string) now()->getTimestamp())
            ->assertJsonPath('positions_at', Carbon::parse('2026-12-08 09:00:40')->getTimestamp());
    }
}
