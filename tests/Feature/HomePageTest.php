<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_homepage_shows_live_figures_and_flights_passengers_and_pilots(): void
    {
        Airport::create(['icao' => 'YSSY', 'name' => 'Sydney Kingsford Smith', 'lat' => -33.946, 'lon' => 151.177, 'is_vatpac' => true]);
        Airport::create(['icao' => 'YMML', 'name' => 'Melbourne', 'lat' => -37.669, 'lon' => 144.841, 'is_vatpac' => true]);

        // One flight today, two more this week (two pilots in all), one by a third pilot over a month ago
        foreach ([[1001, 'YSSY', 'YMML', 5], [1001, 'YMML', 'YSSY', 48], [1002, 'YSSY', 'YMML', 72], [1003, 'YSSY', 'YMML', 24 * 40]] as $i => [$cid, $dep, $arr, $hours]) {
            $flight = Flight::create([
                'cid' => $cid, 'callsign' => "QFA{$i}", 'dep' => $dep, 'arr' => $arr, 'aircraft_icao' => 'B738',
                'logon_time' => now()->subHours($hours), 'departed_at' => now()->subHours($hours), 'landed_at' => now()->subHours($hours)->addHour(),
            ]);
        }

        $passenger = fn (string $status) => Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => 'YMML', 'current_icao' => 'YSSY', 'status' => $status,
            'generated_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        $passenger('waiting');
        $passenger('waiting');
        $done = $passenger('completed');
        $passenger('stranded');
        PassengerFlightHistory::create(['passenger_id' => $done->id, 'flight_id' => $flight->id, 'callsign' => 'QFA0', 'dep' => 'YSSY', 'arr' => 'YMML', 'departed_at' => now()->subDay(), 'landed_at' => now()->subDay()]);

        FlightSession::create(['cid' => 1004, 'callsign' => 'VOZ1', 'logon_time' => now(), 'dep' => 'YSSY', 'arr' => 'YMML', 'status' => 'airborne', 'relevant' => true, 'last_seen_at' => now()]);

        Cache::flush();
        $this->get('/')->assertOk()
            ->assertSeeText('1 flight tracked now')
            ->assertSeeText('Passengers waiting')
            ->assertSeeText('50% of finished trips got there')
            ->assertSeeText('flights recorded in VATPAC')
            ->assertSeeText('Last 24 hours')
            ->assertSeeText('Last 30 days')
            ->assertSeeText('pilots have flown with OzPax')
            ->assertSeeText('Sydney Kingsford Smith')
            ->assertSeeText('Busiest airports this week');

        $stats = Cache::get('home.stats.v2');
        $this->assertSame(['total' => 4, 'day' => 1, 'week' => 3, 'month' => 3], $stats['flights']);
        $this->assertSame(['total' => 3, 'day' => 1, 'week' => 2, 'month' => 2], $stats['pilots']);
        $this->assertSame(['total' => 4, 'day' => 4, 'week' => 4, 'month' => 4], array_intersect_key($stats['passengers'], ['total' => 0, 'day' => 0, 'week' => 0, 'month' => 0]));
        $this->assertSame(2, $stats['live']['waiting']);
        $this->assertEqualsCanonicalizing(['YSSY', 'YMML'], array_column($stats['airports'], 'icao')); // 3 movements each
        $this->assertSame(3, array_sum(array_column($stats['days'], 'flights')));
    }

    public function test_the_homepage_copes_with_no_data(): void
    {
        $this->get('/')->assertOk()->assertSeeText('No flights recorded this week yet.')
            ->assertSee('js/intro.js?v=', false)->assertSee("classList.add('intro')", false);
    }
}
