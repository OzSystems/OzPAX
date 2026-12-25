<?php

namespace Tests\Feature;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PilotStatsApiTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 1234567;

    private const AUTH = ['Authorization' => 'Bearer bot_key'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        config(['services.bot.token' => 'bot_key']);

        Airport::create(['icao' => 'YSSY', 'name' => 'Sydney', 'lat' => -33.946, 'lon' => 151.177, 'is_vatpac' => true]);
        AircraftType::create(['icao_type' => 'B738', 'name' => 'Boeing 737-800', 'max_pax' => 180, 'is_estimate' => false]);
    }

    private function flight(string $dep, string $arr, string $type, ?string $landed, int $pax = 0, int $cid = self::ME): void
    {
        $at = Carbon::parse($landed ?? '2026-12-15 09:00');
        $flight = Flight::create([
            'cid' => $cid, 'callsign' => 'QFA1', 'dep' => $dep, 'arr' => $arr, 'aircraft_icao' => $type,
            'logon_time' => $at->copy()->subHours(2), 'departed_at' => $at->copy()->subHour(), 'landed_at' => $landed ? $at : null,
        ]);

        for ($i = 0; $i < $pax; $i++) {
            $passenger = Passenger::create([
                'origin_icao' => $dep, 'destination_icao' => $arr, 'current_icao' => $arr,
                'status' => 'completed', 'generated_at' => now(), 'last_movement_at' => now(),
            ]);
            PassengerFlightHistory::create([
                'passenger_id' => $passenger->id, 'flight_id' => $flight->id, 'callsign' => 'QFA1', 'dep' => $dep, 'arr' => $arr,
                'aircraft_icao' => $type, 'departed_at' => $flight->departed_at, 'landed_at' => $at,
            ]);
        }
    }

    public function test_it_needs_the_bots_token_and_a_cid(): void
    {
        $this->getJson('/api/v1/pilot-stats?cid=1')->assertUnauthorized();
        $this->getJson('/api/v1/pilot-stats?cid=1', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->getJson('/api/v1/pilot-stats', self::AUTH)->assertUnprocessable();

        config(['services.bot.token' => null]);
        $this->getJson('/api/v1/pilot-stats?cid=1', self::AUTH)->assertNotFound();
    }

    public function test_it_gives_the_month_and_the_year_so_far(): void
    {
        $this->flight('YSSY', 'YMML', 'B738', '2026-12-01 00:00', 2); // the month's first moment
        $this->flight('YMML', 'YBBN', 'A320', '2026-11-30 23:59', 1);
        $this->flight('YMML', 'YBBN', 'A320', '2026-03-01 09:00');
        $this->flight('YSSY', 'YBBN', 'A320', '2026-02-01 09:00');
        $this->flight('YPPH', 'YPAD', 'B77W', '2025-12-31 23:59', 3);               // last year
        $this->flight('YPPH', 'YPAD', 'B77W', null);                               // not landed
        $this->flight('YPPH', 'YPAD', 'B77W', '2026-12-02 09:00', 4, 7654321);      // someone else

        $this->getJson('/api/v1/pilot-stats?cid='.self::ME, self::AUTH)->assertOk()->assertExactJson([
            'month' => [
                'flights' => 1, 'passengers' => 2,
                'top_route' => ['dep' => 'YSSY', 'arr' => 'YMML', 'flights' => 1],
                'top_departure' => ['icao' => 'YSSY', 'name' => 'Sydney', 'flights' => 1],
                'top_arrival' => ['icao' => 'YMML', 'name' => null, 'flights' => 1],
                'top_aircraft' => ['icao' => 'B738', 'name' => 'Boeing 737-800', 'flights' => 1],
            ],
            'year' => [
                'flights' => 4, 'passengers' => 3,
                'top_route' => ['dep' => 'YMML', 'arr' => 'YBBN', 'flights' => 2],
                // Two departures each: the one with more passengers
                'top_departure' => ['icao' => 'YSSY', 'name' => 'Sydney', 'flights' => 2],
                'top_arrival' => ['icao' => 'YBBN', 'name' => null, 'flights' => 3],
                'top_aircraft' => ['icao' => 'A320', 'name' => null, 'flights' => 3],
            ],
        ]);
    }

    public function test_a_pilot_with_no_flights_gets_zeros(): void
    {
        $this->getJson('/api/v1/pilot-stats?cid='.self::ME, self::AUTH)->assertOk()
            ->assertJsonPath('year.flights', 0)->assertJsonPath('year.passengers', 0)->assertJsonPath('year.top_route', null);
    }
}
