<?php

namespace Tests\Feature;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Models\PassengerName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RoundupTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/roundup?from=2026-12-06T07:00:00Z&to=2026-12-13T07:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.roundup.token' => 'pax_key']);

        foreach ([['YSSY', 'Sydney', -33.946, 151.177], ['YMML', 'Melbourne', -37.669, 144.841], ['YBBN', 'Brisbane', -27.384, 153.117], ['YPPH', 'Perth', -31.940, 115.967]] as [$icao, $name, $lat, $lon]) {
            Airport::create(['icao' => $icao, 'name' => $name, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true]);
        }
        AircraftType::create(['icao_type' => 'B738', 'name' => 'Boeing 737-800', 'max_pax' => 3, 'is_estimate' => false]);
    }

    private function passenger(string $destination, ?string $name = null, string $generated = '2026-12-07 00:00'): Passenger
    {
        return Passenger::create([
            'name_id' => $name ? PassengerName::create(['full_name' => $name, 'source' => 'test'])->id : null,
            'origin_icao' => 'YPPH', 'destination_icao' => $destination, 'current_icao' => $destination,
            'status' => 'completed', 'generated_at' => $generated, 'last_movement_at' => now(),
        ]);
    }

    private function flight(int $cid, string $callsign, string $dep, string $arr, string $landed, array $passengers = []): Flight
    {
        $landedAt = Carbon::parse($landed);
        $flight = Flight::create([
            'cid' => $cid, 'callsign' => $callsign, 'dep' => $dep, 'arr' => $arr, 'aircraft_icao' => 'B738',
            'logon_time' => $landedAt->copy()->subHours(3), 'departed_at' => $landedAt->copy()->subMinutes(90), 'landed_at' => $landedAt,
        ]);
        foreach ($passengers as $p) {
            PassengerFlightHistory::create([
                'passenger_id' => $p->id, 'flight_id' => $flight->id, 'callsign' => $callsign, 'dep' => $dep, 'arr' => $arr,
                'aircraft_icao' => 'B738', 'departed_at' => $flight->departed_at, 'landed_at' => $landedAt,
            ]);
        }

        return $flight;
    }

    public function test_it_is_off_without_a_token_and_refuses_the_wrong_one(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->getJson(self::URL, ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

        config(['services.roundup.token' => null]);
        $this->getJson(self::URL, ['Authorization' => 'Bearer pax_key'])->assertNotFound();
    }

    public function test_a_period_must_make_sense(): void
    {
        $auth = ['Authorization' => 'Bearer pax_key'];
        $this->getJson('/api/v1/roundup?from=2026-12-13&to=2026-12-06', $auth)->assertUnprocessable();
        $this->getJson('/api/v1/roundup?from=2026-01-01&to=2026-12-06', $auth)->assertUnprocessable();
        $this->getJson('/api/v1/roundup?from=nonsense', $auth)->assertUnprocessable();
    }

    public function test_the_week_is_counted(): void
    {
        $alice = $this->passenger('YBBN', 'Alice Example', '2026-11-30 00:00');
        $bob = $this->passenger('YMML', 'Bob Example');
        $carol = $this->passenger('YMML');

        // Before the week: Alice's journey begins in Perth
        $this->flight(111, 'QFA580', 'YPPH', 'YSSY', '2026-12-01 09:00', [$alice, $this->passenger('YSSY', null, '2026-11-30 00:00')]);
        // In the week: Alice connects in Melbourne and finishes in Brisbane
        $this->flight(222, 'QFA401', 'YSSY', 'YMML', '2026-12-08 09:00', [$alice, $bob, $carol]);
        $this->flight(222, 'QFA610', 'YMML', 'YBBN', '2026-12-08 12:00', [$alice]);
        $this->flight(333, 'VOZ9', 'YBBN', 'YSSY', '2026-12-09 08:00');
        // After it
        $this->flight(333, 'VOZ10', 'YSSY', 'YBBN', '2026-12-14 08:00', [$this->passenger('YBBN', null, '2026-12-14 00:00')]);

        $data = $this->getJson(self::URL, ['Authorization' => 'Bearer pax_key'])->assertOk()->json();

        $this->assertSame(3, $data['total']['flights']);
        $this->assertSame(2, $data['total']['pilots']);
        $this->assertSame(4, $data['total']['passengers']);
        $this->assertSame(3, $data['total']['unique_passengers']);
        $this->assertSame(3, $data['total']['delivered']);
        $this->assertSame(1, $data['total']['connecting']);
        $this->assertSame(270, $data['total']['minutes']);
        $this->assertSame(1, $data['total']['full_flights']); // QFA401: 3 of 3 seats
        $this->assertSame(2, $data['total']['generated']); // Bob and Carol; Alice set out before the week

        // Every pilot counts, with passengers or without
        $this->assertSame([
            ['cid' => 222, 'flights' => 2, 'minutes' => 180, 'passengers' => 4],
            ['cid' => 333, 'flights' => 1, 'minutes' => 90, 'passengers' => 0],
        ], $data['most_flights']);
        $this->assertArrayNotHasKey('top_pilots', $data);
        $this->assertArrayNotHasKey('busiest_flights', $data);
        // Melbourne-Brisbane (about 750 nm) is the longest of the three
        $this->assertSame('QFA610', $data['longest_flights'][0]['callsign']);
        $this->assertSame('QFA610', $data['longest_time'][0]['callsign']);
        // Three routes flown once each: in order of their airports
        $this->assertSame(['YBBN', 'YSSY', 1, 1], [$data['top_routes'][0]['dep'], $data['top_routes'][0]['arr'], $data['top_routes'][0]['flights'], $data['top_routes'][0]['pilots']]);
        $this->assertSame([['type' => 'B738', 'name' => 'Boeing 737-800', 'flights' => 3, 'pilots' => 2, 'minutes' => 270, 'passengers' => 4]], $data['top_aircraft']);
        $this->assertSame([['code' => 'QFA', 'flights' => 2, 'pilots' => 1], ['code' => 'VOZ', 'flights' => 1, 'pilots' => 1]], $data['top_airlines']);
        $this->assertSame(['cid' => 222, 'airports' => 3, 'flights' => 2], $data['most_airports']);
        $this->assertSame(['icao' => 'YBBN', 'movements' => 2, 'departures' => 1, 'arrivals' => 1], array_intersect_key($data['top_airports'][0], array_flip(['icao', 'movements', 'departures', 'arrivals'])));
        $this->assertSame(3, $data['total']['airports']);
        $this->assertSame(1, $data['total']['aircraft_types']);
        $this->assertSame(90, $data['total']['average_minutes']);
        $this->assertSame(['domestic' => ['flights' => 3, 'minutes' => 270], 'inbound' => ['flights' => 0, 'minutes' => 0], 'outbound' => ['flights' => 0, 'minutes' => 0]], $data['types']);
        $this->assertSame(['date' => '2026-12-08', 'flights' => 2, 'pilots' => 1], array_intersect_key($data['busiest_day'], array_flip(['date', 'flights', 'pilots'])));

        $this->assertSame(['name' => 'Alice Example', 'legs' => 2, 'route' => ['YSSY', 'YMML', 'YBBN']], array_intersect_key($data['frequent_flyer'], array_flip(['name', 'legs', 'route'])));
        // Her whole journey, from Perth, though it began before the week
        $this->assertSame('Alice Example', $data['epic_journey']['name']);
        $this->assertSame(['YPPH', 'YSSY', 'YMML', 'YBBN'], $data['epic_journey']['route']);
        $this->assertSame(3, $data['epic_journey']['legs']);
    }

    public function test_flights_to_and_from_outside_vatpac_are_inbound_and_outbound(): void
    {
        Airport::create(['icao' => 'NZAA', 'name' => 'Auckland', 'lat' => -37.008, 'lon' => 174.792, 'is_vatpac' => false]);
        Airport::create(['icao' => 'YSCB', 'name' => 'Canberra', 'lat' => -35.307, 'lon' => 149.195, 'is_vatpac' => true]);
        Airport::create(['icao' => 'NFFN', 'name' => 'Nadi Intl', 'lat' => -17.755, 'lon' => 177.443, 'is_vatpac' => false]);
        $this->flight(444, 'ANZ104', 'YSSY', 'NZAA', '2026-12-08 09:00');
        $this->flight(444, 'ANZ103', 'NZAA', 'YSSY', '2026-12-09 09:00');
        $this->flight(555, 'QFA123', 'YSSY', 'YMML', '2026-12-10 09:00');
        $this->flight(666, 'VOZ47', 'YSCB', 'YMML', '2026-12-11 09:00');
        $this->flight(777, 'FJI910', 'NFFN', 'YSSY', '2026-12-11 10:00');

        $types = $this->getJson(self::URL, ['Authorization' => 'Bearer pax_key'])->assertOk()->json('types');

        $this->assertSame(['domestic' => 2, 'inbound' => 2, 'outbound' => 1], array_map(fn ($t) => $t['flights'], $types));

        $data = $this->getJson(self::URL, ['Authorization' => 'Bearer pax_key'])->json();
        // Both directions as one pair
        $this->assertSame(['a' => 'NZAA', 'b' => 'YSSY', 'flights' => 2, 'a_to_b' => 1, 'b_to_a' => 1, 'pilots' => 1],
            array_intersect_key($data['top_route_pairs'][0], array_flip(['a', 'b', 'flights', 'a_to_b', 'b_to_a', 'pilots'])));
        // Sydney, Melbourne and Nadi are major; Auckland, overseas, is neither major nor regional
        $this->assertSame(['YSSY', 'YMML', 'NFFN'], array_column($data['major_airports'], 'icao'));
        $this->assertNotContains('NZAA', array_column($data['regional_airports'], 'icao'));
        $this->assertSame(['YSCB'], array_column($data['regional_airports'], 'icao'));
    }
}
