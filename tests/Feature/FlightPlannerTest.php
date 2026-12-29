<?php

namespace Tests\Feature;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Models\User;
use App\Services\FlightPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlightPlannerTest extends TestCase
{
    use RefreshDatabase;

    /** icao => [lat, lon, tier] */
    private const AIRPORTS = [
        'YSSY' => [-33.946, 151.177, 1],
        'YMML' => [-37.669, 144.841, 1],
        'YMHB' => [-42.836, 147.510, 2],
        'YBBN' => [-27.384, 153.117, 1],
    ];

    private int $flightSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 09:00:00');
        config(['cache.stores.file.path' => storage_path('framework/testing/cache')]);
        Cache::store('file')->flush();

        foreach (self::AIRPORTS as $icao => [$lat, $lon, $tier]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true, 'tier' => $tier]);
        }

        config(['passengers.min_connection_flights' => 10, 'passengers.hop_min_tier' => 4, 'passengers.max_hops' => 3]);
        AircraftType::create(['icao_type' => 'C208', 'name' => 'Cessna 208 Caravan', 'max_pax' => 9, 'is_estimate' => false]);
    }

    public function test_it_counts_direct_and_connecting_passengers_and_ranks_the_fullest_flight_first(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YMHB', 20);
        $this->flights('YSSY', 'YBBN', 20);

        $this->waiting('YSSY', 'YMML', 4);
        $this->waiting('YSSY', 'YMHB', 3); // connects via YMML
        $this->waiting('YSSY', 'YBBN', 5);
        $this->waiting('YMML', 'YSSY', 2);

        $plan = app(FlightPlanner::class)->plan(null, null, 'C208', null);

        $this->assertSame(9, $plan['seats']);
        $first = $plan['routes'][0];
        $this->assertSame(['YSSY', 'YMML', 4, 3, 7], [$first['dep'], $first['arr'], $first['direct'], $first['connecting'], $first['estimate']]);
        $this->assertSame(['YMHB' => 3], $first['vias']);
        $this->assertSame(['YSSY', 'YBBN', 5], [$plan['routes'][1]['dep'], $plan['routes'][1]['arr'], $plan['routes'][1]['estimate']]);
        $this->assertContains('YMML>YSSY', array_map(fn ($r) => $r['dep'].'>'.$r['arr'], $plan['routes']));

        // Seats cap the estimate; a distance limit drops longer flights
        AircraftType::create(['icao_type' => 'C172', 'name' => 'Cessna 172', 'max_pax' => 3, 'is_estimate' => false]);
        $this->assertSame(3, app(FlightPlanner::class)->plan('YSSY', 'YMML', 'C172', null)['routes'][0]['estimate']);
        $this->assertSame(AircraftType::FALLBACK_MAX_PAX, app(FlightPlanner::class)->plan('YSSY', 'YMML', 'XXXX', null)['seats']);
        $short = app(FlightPlanner::class)->plan('YSSY', null, null, 390);
        $this->assertSame(['YMML'], array_column($short['routes'], 'arr'));
    }

    public function test_flights_beyond_the_aircrafts_range_are_left_out(): void
    {
        Airport::create(['icao' => 'YPPH', 'name' => 'Perth', 'lat' => -31.940, 'lon' => 115.967, 'is_vatpac' => true, 'tier' => 1]);
        AircraftType::create(['icao_type' => 'DH8D', 'name' => 'Dash 8 Q400', 'max_pax' => 78, 'is_estimate' => false]);
        AircraftType::create(['icao_type' => 'B738', 'name' => 'Boeing 737-800', 'max_pax' => 189, 'is_estimate' => false]);
        $this->flights('YSSY', 'YPPH', 20);
        $this->flights('YSSY', 'YMML', 20);
        $this->waiting('YSSY', 'YPPH', 6);
        $this->waiting('YSSY', 'YMML', 2);

        $arrivals = fn (?string $aircraft) => array_column(app(FlightPlanner::class)->plan('YSSY', null, $aircraft, null)['routes'], 'arr');
        $this->assertNotContains('YPPH', $arrivals('DH8D'));
        $this->assertContains('YMML', $arrivals('DH8D'));
        $this->assertContains('YPPH', $arrivals('B738'));
        $this->assertContains('YPPH', $arrivals(null));
        $this->assertContains('YPPH', $arrivals('ZZZZ')); // no range known, so no limit

        // A flight already filed counts its passengers whatever its length
        $this->assertSame(6, app(FlightPlanner::class)->plan('YSSY', 'YPPH', 'DH8D', null, 1, withinRange: false)['routes'][0]['direct']);

        $this->actingAs($this->user())->get('/dashboard?dep=YSSY&aircraft=DH8D')->assertOk()->assertSeeText('Only flights within its range of about 1,100 nm are shown.');
        $this->actingAs($this->user())->get('/dashboard?dep=YSSY&arr=YPPH&aircraft=DH8D')->assertOk()->assertSeeText('nm, too far for the Dash 8 Q400.');
    }

    public function test_the_page_needs_a_sign_in_and_shows_suggestions(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->waiting('YSSY', 'YMML', 2);

        $this->get('/dashboard?dep=YSSY')->assertRedirect('/auth/sso/login');
        $this->get('/dashboard/plan-flight?dep=YSSY&aircraft=C208')->assertRedirect('/dashboard?dep=YSSY&aircraft=C208'); // its old page

        $this->actingAs($this->user())->get('/dashboard')->assertOk()->assertSeeText('Where to next?')->assertDontSeeText('Suggested flights');
        $this->actingAs($this->user())->get('/dashboard?dep=yssy&aircraft=c208')->assertOk()
            ->assertSeeText('Suggested flights')
            ->assertSeeText('Cessna 208 Caravan, 9 seats')
            ->assertSee('YSSY &rarr; YMML', false);
        $this->actingAs($this->user())->get('/dashboard?dep=YMHB')->assertOk()->assertSeeText('Nobody waiting at YMHB');
        $this->actingAs($this->user())->get('/dashboard?dep=Sydney')->assertOk()->assertSeeText('Check the form')->assertDontSeeText('Suggested flights');

        // Asked for in place: only the planner, and never kept by the browser as the page
        $part = $this->actingAs($this->user())->get('/dashboard?dep=YSSY', ['X-Fragment' => 'planner'])->assertOk()
            ->assertSeeText('Suggested flights')->assertDontSee('<html', false)->assertDontSeeText('Recent flights');
        $this->assertStringContainsString('no-store', $part->headers->get('Cache-Control'));
    }

    public function test_the_reset_deletes_passengers_from_before_the_date_and_their_records(): void
    {
        $old = $this->waiting('YSSY', 'YMML', 1, '2026-12-10 08:00:00')->first();
        $new = $this->waiting('YSSY', 'YMML', 1, '2026-12-14 00:00:00')->first();

        foreach ([$old, $new] as $p) {
            PassengerFlightHistory::create(['passenger_id' => $p->id, 'callsign' => 'X', 'dep' => 'YBBN', 'arr' => 'YSSY', 'departed_at' => now(), 'landed_at' => now()]);
            PassengerEvent::record([$p->id], PassengerEvent::BOARDED, 'YBBN', 'x');
        }
        $decision = fn (string $at) => BoardingDecision::create(['callsign' => 'X', 'dep' => 'YSSY', 'candidates' => [], 'groups' => [], 'decided_at' => $at]);
        $decision('2026-12-13 23:59:00');
        $decision('2026-12-15 10:00:00');

        $this->artisan('passengers:reset', ['before' => '2026-12-14'])
            ->expectsConfirmation('Delete all of this? It cannot be undone.', 'no')
            ->assertSuccessful();
        $this->assertSame(2, Passenger::count());

        $this->artisan('passengers:reset', ['before' => '2026-12-14', '--force' => true])->assertSuccessful();

        $this->assertSame([$new->id], Passenger::pluck('id')->all());
        $this->assertSame([$new->id], PassengerFlightHistory::pluck('passenger_id')->all());
        $this->assertSame([$new->id], PassengerEvent::pluck('passenger_id')->all());
        $this->assertSame(1, BoardingDecision::count());

        $this->artisan('passengers:reset', ['before' => 'not a date'])->assertFailed();
    }

    public function test_the_bot_reads_the_top_flights_with_its_token(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YSSY', 'YBBN', 20);
        $this->waiting('YSSY', 'YMML', 4);
        $this->waiting('YSSY', 'YBBN', 6);

        $this->getJson('/api/v1/plan-flight')->assertNotFound(); // off without a token

        config(['services.bot.token' => 'bot_key']);
        $this->getJson('/api/v1/plan-flight')->assertUnauthorized();
        $this->getJson('/api/v1/plan-flight', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

        $response = $this->getJson('/api/v1/plan-flight?aircraft=c208&limit=1', ['Authorization' => 'Bearer bot_key'])->assertOk();

        $response->assertJsonPath('seats', 9)
            ->assertJsonPath('aircraft.icao', 'C208')
            ->assertJsonCount(1, 'routes')
            ->assertJsonPath('routes.0.dep', 'YSSY')
            ->assertJsonPath('routes.0.arr', 'YBBN')
            ->assertJsonPath('routes.0.estimate', 6);
        $this->assertStringEndsWith('/dashboard?aircraft=C208', $response->json('plan_url'));
        $this->assertArrayNotHasKey('vias', $response->json('routes.0'));

        $this->getJson('/api/v1/plan-flight?dep=not-an-icao', ['Authorization' => 'Bearer bot_key'])->assertUnprocessable();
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

    /** @return Collection<int, Passenger> */
    private function waiting(string $at, string $destination, int $count, ?string $generated = null)
    {
        return collect(range(1, $count))->map(fn () => Passenger::create([
            'origin_icao' => $at, 'destination_icao' => $destination, 'current_icao' => $at, 'status' => 'waiting',
            'generated_at' => $generated ?? now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]));
    }

    private function user(): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => [], 'attributes' => [],
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }
}
