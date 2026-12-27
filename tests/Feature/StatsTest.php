<?php

namespace Tests\Feature;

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
