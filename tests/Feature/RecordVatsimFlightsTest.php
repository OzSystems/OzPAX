<?php

namespace Tests\Feature;

use App\Jobs\RecordVatsimFlights;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\PassengerFlightHistory;
use App\Services\VatsimClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecordVatsimFlightsTest extends TestCase
{
    use RefreshDatabase;

    private const AIRPORTS = [
        'YSSY' => [-33.946, 151.177],
        'YMML' => [-37.669, 144.841],
    ];

    /** @var array<int, object> the pilots the next poll sees */
    private array $pilots = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.airlabs.key' => null]);
        Carbon::setTestNow('2026-12-08 09:00:00');

        foreach (self::AIRPORTS as $icao => [$lat, $lon]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true, 'altitude' => 20, 'altitude_checked_at' => now()]);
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
    private function poll(string $at, int $groundspeed, string $dep = 'YSSY', string $arr = 'YMML', string $logon = '2026-12-08 08:00:00'): void
    {
        [$lat, $lon] = self::AIRPORTS[$at];
        $this->pilots = [(object) [
            'cid' => 1234567, 'callsign' => 'QFA401', 'logon_time' => $logon,
            'latitude' => $lat, 'longitude' => $lon, 'altitude' => $groundspeed > 0 ? 5000 : 20,
            'groundspeed' => $groundspeed, 'heading' => 180,
            'flight_plan' => (object) ['departure' => $dep, 'arrival' => $arr, 'aircraft_short' => 'B738', 'deptime' => '0000'],
        ]];

        app()->call([new RecordVatsimFlights, 'handle']);
        Carbon::setTestNow(now()->addMinute());
    }

    public function test_a_flight_seen_from_takeoff_to_landing_is_recorded(): void
    {
        $this->poll('YSSY', 0);
        $this->poll('YSSY', 150); // takeoff, at the filed departure
        Carbon::setTestNow(now()->addMinutes(80));
        $this->poll('YMML', 20); // down at the filed arrival

        $flight = Flight::sole();
        $this->assertSame(['YSSY', 'YMML'], [$flight->dep, $flight->arr]);
        $this->assertSame(81, (int) $flight->departed_at->diffInMinutes($flight->landed_at));
    }

    public function test_circuits_flown_after_landing_without_refiling_are_not_flights(): void
    {
        $this->poll('YSSY', 0);
        $this->poll('YSSY', 150);
        Carbon::setTestNow(now()->addMinutes(80));
        $this->poll('YMML', 20);
        $this->assertSame(1, Flight::count());

        // Still filed YSSY -> YMML, taking off from and landing back at Melbourne
        foreach (range(1, 3) as $circuit) {
            $this->poll('YMML', 0);
            $this->poll('YMML', 120);
            // Long enough that Sydney to Melbourne would not be impossibly fast: only the takeoff check stops it
            Carbon::setTestNow(now()->addMinutes(40));
            $this->poll('YMML', 20);
        }

        $this->assertSame(1, Flight::count());
    }

    public function test_a_flight_faster_than_any_aircraft_is_not_recorded(): void
    {
        // Takes off from Sydney and is down in Melbourne a minute later (slewed, or reconnected there)
        $this->poll('YSSY', 0);
        $this->poll('YSSY', 150);
        $this->poll('YMML', 20);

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
}
