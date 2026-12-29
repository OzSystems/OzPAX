<?php

namespace Tests\Feature;

use App\Jobs\RecordVatsimFlights;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Models\PassengerName;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class StatsTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 1234567;

    private const SOMEONE_ELSE = 7654321;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');

        foreach ([['YSSY', 'Sydney', -33.946, 151.177], ['YMML', 'Melbourne', -37.669, 144.841], ['YBBN', 'Brisbane', -27.384, 153.117]] as [$icao, $name, $lat, $lon]) {
            Airport::create(['icao' => $icao, 'name' => $name, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true]);
        }
        AircraftType::create(['icao_type' => 'B738', 'name' => 'Boeing 737-800', 'max_pax' => 4, 'is_estimate' => false]);
    }

    private function user(int $cid = self::ME): User
    {
        return User::fromAccount([
            'cid' => $cid, 'active' => true, 'roles' => [], 'attributes' => [],
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => "Test M {$cid}"],
        ]);
    }

    /** A landed flight with these passengers on board, each [passenger, final destination]. */
    private function flight(int $cid, string $callsign, string $dep, string $arr, string $landed, array $passengers = []): Flight
    {
        $landedAt = Carbon::parse($landed);
        $flight = Flight::create([
            'cid' => $cid, 'callsign' => $callsign, 'dep' => $dep, 'arr' => $arr, 'aircraft_icao' => 'B738',
            'logon_time' => $landedAt->copy()->subHours(2), 'departed_at' => $landedAt->copy()->subMinutes(85), 'landed_at' => $landedAt,
        ]);

        foreach ($passengers as $passenger) {
            PassengerFlightHistory::create([
                'passenger_id' => $passenger->id, 'flight_id' => $flight->id, 'callsign' => $callsign,
                'dep' => $dep, 'arr' => $arr, 'aircraft_icao' => 'B738', 'departed_at' => $flight->departed_at, 'landed_at' => $landedAt,
            ]);
        }

        return $flight;
    }

    private function passenger(string $destination, ?string $name = null): Passenger
    {
        return Passenger::create([
            'name_id' => $name ? PassengerName::create(['full_name' => $name, 'source' => 'test'])->id : null,
            'origin_icao' => 'YSSY', 'destination_icao' => $destination, 'current_icao' => $destination,
            'status' => 'completed', 'generated_at' => now(), 'last_movement_at' => now(),
        ]);
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get('/dashboard/stats')->assertRedirect('/auth/sso/login');
    }

    public function test_a_pilot_with_no_flights_is_told_how_to_get_some(): void
    {
        $this->actingAs($this->user())->get('/dashboard/stats')
            ->assertOk()->assertSee('No flights tracked yet')->assertSee('CID '.self::ME);
    }

    public function test_a_pilot_sees_their_own_flights_and_passengers(): void
    {
        $alice = $this->passenger('YBBN', 'Alice Example');
        $bob = $this->passenger('YMML', 'Bob Example');
        $carol = $this->passenger('YMML');

        // Alice connects in Melbourne on to Brisbane; Bob and Carol end their trips in Melbourne
        $this->flight(self::ME, 'QFA401', 'YSSY', 'YMML', '2026-11-02 09:00', [$alice, $bob, $carol]);
        $this->flight(self::ME, 'QFA610', 'YMML', 'YBBN', '2026-11-03 12:00', [$alice]);
        $this->flight(self::ME, 'QFA9', 'YBBN', 'YSSY', '2025-06-01 08:00');
        // Someone else's flight, with a passenger, must not count
        $this->flight(self::SOMEONE_ELSE, 'VOZ800', 'YSSY', 'YMML', '2026-11-04 09:00', [$this->passenger('YMML'), $this->passenger('YMML'), $this->passenger('YMML'), $this->passenger('YMML'), $this->passenger('YMML')]);

        $response = $this->actingAs($this->user())->get('/dashboard/stats')->assertOk();
        $my = $response->viewData('stats');
        $stats = $my['summary'];

        $this->assertSame(3, $stats['flights']);
        $this->assertSame(2, $stats['flights_with_pax']);
        $this->assertSame(4, $stats['pax']);
        $this->assertSame(3, $stats['unique_pax']);
        $this->assertSame(3, $stats['delivered']); // Bob, Carol, then Alice in Brisbane
        $this->assertSame(1, $stats['connecting']); // Alice in Melbourne
        $this->assertSame(3 * 85, $stats['minutes']);
        $this->assertSame(0, $stats['full_flights']); // 3 of 4 seats at best: never full
        $this->assertEqualsWithDelta((3 / 4 + 1 / 4) / 2, $stats['avg_load'], 0.0001);
        $this->assertSame(3, $stats['airports']);
        $this->assertGreaterThan(1000, $stats['distance_nm']);

        // Behind the other pilot, who moved five
        $this->assertSame(['position' => 2, 'pilots' => 2], array_intersect_key($my['rank'], ['position' => 0, 'pilots' => 0]));

        $this->assertSame('Alice Example', $my['frequentFlyers']->first()->name);
        $this->assertSame(2, (int) $my['frequentFlyers']->first()->legs);

        $response->assertSee('QFA401')->assertSee('QFA9')->assertDontSee('VOZ800');
    }

    public function test_a_year_shows_only_that_year(): void
    {
        $this->flight(self::ME, 'QFA401', 'YSSY', 'YMML', '2026-11-02 09:00', [$this->passenger('YMML')]);
        $this->flight(self::ME, 'QFA9', 'YBBN', 'YSSY', '2025-06-01 08:00');

        $response = $this->actingAs($this->user())->get('/dashboard/stats?year=2025', ['X-Fragment' => 'stats'])->assertOk();

        $this->assertSame(2025, $response->viewData('year'));
        $this->assertSame([2026, 2025], $response->viewData('years'));
        $this->assertSame(1, $response->viewData('summary')['flights']);
        $this->assertSame(0, $response->viewData('summary')['pax']);
        $response->assertSee('QFA9')->assertDontSee('QFA401')->assertDontSee('<html', false);

        // A year with nothing in it is all time
        $this->assertNull($this->actingAs($this->user())->get('/dashboard/stats?year=1999')->viewData('stats')['year']);
    }

    public function test_a_flight_in_progress_shows_who_is_on_board(): void
    {
        $session = FlightSession::create([
            'cid' => self::ME, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YMML', 'aircraft_icao' => 'B738',
            'logon_time' => now()->subHour(), 'relevant' => true, 'status' => 'airborne', 'altitude' => 36000, 'last_seen_at' => now(),
        ]);
        $this->passenger('YMML')->update(['status' => 'boarded', 'boarded_flight_session_id' => $session->id]);

        $this->actingAs($this->user())->get('/dashboard')
            ->assertOk()->assertSee('QFA1')->assertSeeText('1 passenger on board')->assertSee('36,000 ft');
    }

    public function test_a_parked_flight_is_boarding_only_at_its_departure(): void
    {
        $session = FlightSession::create([
            'cid' => self::ME, 'callsign' => 'RCL11', 'dep' => 'YSSY', 'arr' => 'YMML', 'aircraft_icao' => 'B738', 'lat' => -33.946, 'lon' => 151.177,
            'logon_time' => now()->subHour(), 'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);
        $label = fn () => $this->actingAs($this->user())->get('/dashboard')->assertOk();
        $label()->assertSee('<span class="now-state">Boarding</span>', false)->assertSee('phase-boarding"', false);

        $session->update(['boarding_locked_at' => now()]);
        $label()->assertSee('<span class="now-state">Doors closed</span>', false)->assertSee('phase-closed"', false);

        // Landed: a new session at the arrival, the old plan still filed
        $session->update(['boarding_locked_at' => null, 'connected_on_ground' => false, 'lat' => -37.670, 'lon' => 144.840]);
        $label()->assertSee('<span class="now-state">Arrived</span>', false)->assertSee('phase-arrived"', false);

        // Refiled from there
        $session->update(['connected_on_ground' => true, 'dep' => 'YMML', 'arr' => 'YSSY']);
        $label()->assertSee('<span class="now-state">Boarding</span>', false)->assertSee('phase-boarding"', false);

        // Parked at neither end of the plan
        $session->update(['connected_on_ground' => false, 'dep' => 'YSSY', 'arr' => 'YMML', 'lat' => -27.384, 'lon' => 153.117]);
        $label()->assertSee('<span class="now-state">On the ground</span>', false)->assertSee('phase-ground"', false);
    }

    public function test_a_boarding_flight_shows_who_at_the_terminal_would_take_it(): void
    {
        $waiting = fn (string $to, string $at = 'YSSY') => Passenger::create([
            'origin_icao' => $at, 'destination_icao' => $to, 'current_icao' => $at, 'status' => 'waiting',
            'generated_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        // More than its 4 seats; not those going elsewhere or waiting somewhere else
        foreach (range(1, 6) as $_) {
            $waiting('YMML');
        }
        $waiting('YBBN');
        $waiting('YMML', 'YBBN');

        $session = FlightSession::create([
            'cid' => self::ME, 'callsign' => 'QFA401', 'dep' => 'YSSY', 'arr' => 'YMML', 'aircraft_icao' => 'B738', 'lat' => -33.946, 'lon' => 151.177,
            'logon_time' => now()->subHour(), 'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);
        $this->actingAs($this->user())->get('/dashboard')->assertOk()
            ->assertSeeText('0 passengers on board')->assertSeeText('6 waiting to fly direct')->assertSeeText('0 waiting to connect at YMML')
            ->assertSeeText('Passengers board as soon as you push back');

        Cache::put(RecordVatsimFlights::BOARDING_TIMES_KEY, [$session->id => '2026-12-15T10:50:00+00:00']);
        $this->actingAs($this->user())->get('/dashboard')->assertOk()->assertSeeText('Passengers board at 10:50Z, or as soon as you push back');

        // Doors closed: who boarded is settled
        $session->update(['boarding_locked_at' => now()]);
        $this->actingAs($this->user())->get('/dashboard')->assertOk()->assertDontSeeText('waiting to fly direct')->assertDontSeeText('push back');
    }

    public function test_the_dashboard_shows_only_the_last_30_days_in_figures_map_and_list(): void
    {
        Airport::create(['icao' => 'WSSS', 'name' => 'Singapore', 'lat' => 1.359, 'lon' => 103.989, 'is_vatpac' => false]);
        $this->flight(self::ME, 'QFA401', 'YSSY', 'YMML', '2026-12-10 08:00', [$this->passenger('YMML')]);
        $this->flight(self::ME, 'QFA402', 'YMML', 'YSSY', '2026-12-11 08:00');
        $this->flight(self::ME, 'QFA81', 'YSSY', 'WSSS', '2026-12-12 08:00');
        $this->flight(self::ME, 'QFA500', 'YBBN', 'YMML', '2026-11-10 08:00', [$this->passenger('YMML')]);

        $response = $this->actingAs($this->user())->get('/dashboard')->assertOk()->assertSee('Your last 30 days');

        $this->assertSame([3, 1], [$response->viewData('summary')['flights'], $response->viewData('summary')['pax']]);
        $this->assertSame(['QFA81', 'QFA402', 'QFA401'], $response->viewData('recent')->pluck('callsign')->all());

        // There and back is one line; overseas has a line but no airport; Brisbane was too long ago
        $map = $response->viewData('map');
        $this->assertSame(['YSSY' => 3, 'YMML' => 2], array_column($map['airports'], 'visits', 'icao'));
        $this->assertSame([1, 2], array_column($map['routes'], 'flights'));
        $this->assertTrue($map['overseas']);
        // Cropped to the two airports, not the whole country
        $this->assertLessThan(400, $map['view']['w']);
        foreach ($map['airports'] as $a) {
            $this->assertTrue($a['x'] > $map['view']['x'] && $a['x'] < $map['view']['x'] + $map['view']['w'] && $a['y'] > $map['view']['y'] && $a['y'] < $map['view']['y'] + $map['view']['h']);
        }

        // My stats still has everything
        $this->assertSame(4, $response->viewData('stats')['summary']['flights']);
    }

    public function test_my_stats_lists_the_top_three_six_flights_a_page_and_a_map_of_every_route(): void
    {
        foreach (['YPPH' => [-31.94, 115.967], 'YPAD' => [-34.945, 138.531], 'YBCS' => [-16.886, 145.755]] as $icao => [$lat, $lon]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true]);
        }
        foreach (['YMML', 'YBBN', 'YPPH', 'YPAD', 'YBCS', 'YMML', 'YBBN'] as $i => $to) {
            $this->flight(self::ME, "QFA{$i}", 'YSSY', $to, '2026-10-0'.($i + 1).' 08:00');
        }

        $response = $this->actingAs($this->user())->get('/dashboard/stats', ['X-Fragment' => 'stats'])->assertOk()->assertSee('Routes flown')->assertSee('Page 1 of 2');

        foreach (['routes', 'airports'] as $list) {
            $this->assertCount(3, $response->viewData($list));
        }
        $this->assertCount(6, $response->viewData('flights')->items());
        $this->assertCount(6, $response->viewData('map')['airports']);
    }

    public function test_months_before_anything_was_recorded_say_so(): void
    {
        $this->flight(self::SOMEONE_ELSE, 'VOZ1', 'YSSY', 'YMML', '2026-07-27 08:00');
        $this->flight(self::ME, 'QFA401', 'YSSY', 'YMML', '2026-10-02 08:00', [$this->passenger('YMML')]);

        // Jan to June 2026 have no flights recorded by anyone; passengers started on 24 August, so July is missing too
        $this->actingAs($this->user())->get('/dashboard/stats', ['X-Fragment' => 'stats'])->assertOk()
            ->assertSeeInOrder(['Flights by month', 'grid-column: span 6', 'No data available before 27 Jul 2026', 'Routes flown', 'Passengers by month', 'grid-column: span 7', 'No data available before 24 Aug 2026'], false);
    }

    public function test_with_only_older_flights_the_dashboard_points_to_my_stats(): void
    {
        $this->flight(self::ME, 'QFA500', 'YBBN', 'YMML', '2026-10-10 08:00');
        $response = $this->actingAs($this->user())->get('/dashboard')->assertOk()->assertSee('No flights in the last 30 days');
        $this->assertSame([], $response->viewData('map')['airports']);
        $this->assertSame(1, substr_count($response->getContent(), 'class="route-map"')); // only on My stats
    }

    public function test_the_dashboard_offers_the_next_flight_until_one_is_under_way(): void
    {
        // Nothing flown yet: an empty form
        $this->actingAs($this->user())->get('/dashboard')->assertOk()
            ->assertSee('Where to next?')->assertSee('No flights yet')->assertDontSee('value="YMML"', false);

        // From where they last landed, in what they flew
        $this->flight(self::ME, 'QFA401', 'YSSY', 'YMML', '2026-12-10 08:00', [$this->passenger('YMML')]);
        $this->actingAs($this->user())->get('/dashboard')->assertOk()
            ->assertSee('value="YMML"', false)->assertSee('value="B738"', false)->assertSee('QFA401');

        // Flying: the flight instead, its airports named though they haven't landed at Brisbane
        FlightSession::create([
            'cid' => self::ME, 'callsign' => 'QFA9', 'logon_time' => now()->subHour(), 'dep' => 'YMML', 'arr' => 'YBBN', 'aircraft_icao' => 'B738',
            'relevant' => true, 'status' => 'airborne', 'altitude' => 36000, 'last_seen_at' => now(),
        ]);
        $this->actingAs($this->user())->get('/dashboard')->assertOk()
            ->assertSee('In the air at 36,000 ft')->assertSee('Brisbane')->assertSee('Plan your next flight')->assertDontSee('Where to next?');
    }

    public function test_the_dashboard_and_my_stats_are_one_page(): void
    {
        $this->flight(self::ME, 'QFA401', 'YSSY', 'YMML', '2026-12-10 08:00', [$this->passenger('YMML')]);

        foreach (['/dashboard' => 'dashboard', '/dashboard/stats' => 'my-stats'] as $url => $tab) {
            $response = $this->actingAs($this->user())->get($url)->assertOk()
                ->assertSeeText('Recent flights')->assertSeeText('Flight log')->assertDontSeeText('Plan a flight');

            $this->assertSame($tab, $response->viewData('tab'));
            $this->assertSame(1, substr_count($response->getContent(), ' hidden >'));
        }
    }
}
