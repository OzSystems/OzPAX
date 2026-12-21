<?php

namespace Tests\Feature;

use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_map_url_opens_the_one_map_page_on_its_own_view(): void
    {
        foreach (['/flights/live' => 'live', '/flights/past' => 'past-flights', '/flights/recent' => 'recent', '/flights/heatmap' => 'heatmap'] as $url => $view) {
            $this->get($url)
                ->assertOk()
                ->assertSee('<body data-view="'.$view.'">', false)
                ->assertSee('js/maps.js', false)
                ->assertSee('data-view="live"', false)
                ->assertSee('data-view="heatmap"', false);
        }
    }

    public function test_the_view_modules_are_versioned_in_the_import_map(): void
    {
        $page = $this->get('/flights/recent')->getContent();

        foreach (['map-base', 'live', 'past-flights', 'recent', 'heatmap'] as $module) {
            $this->assertMatchesRegularExpression('#"[^"]*/js/'.$module.'\.js":"[^"]*/js/'.$module.'\.js\?v=\d+"#', $page);
        }
    }

    public function test_flights_carry_counts_by_destination_and_names_come_with_the_passenger_list(): void
    {
        $session = FlightSession::create([
            'cid' => 1, 'callsign' => 'QFA1', 'logon_time' => now(), 'dep' => 'YSSY', 'arr' => 'YMML', 'aircraft_icao' => 'B738',
            'lat' => -35, 'lon' => 148, 'altitude' => 35000, 'groundspeed' => 450, 'heading' => 220, 'relevant' => true,
            'status' => 'airborne', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);
        $name = PassengerName::forceCreate(['full_name' => 'Ada Lovelace']);

        foreach (['YMML', 'YMML', 'YMHB'] as $destination) {
            Passenger::create([
                'name_id' => $name->id, 'origin_icao' => 'YSSY', 'destination_icao' => $destination, 'current_icao' => 'YSSY',
                'status' => 'boarded', 'boarded_flight_session_id' => $session->id,
                'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
            ]);
        }

        $flight = $this->getJson('/flights/live/flights')->assertOk()->json('features.0.properties');

        $this->assertSame(3, $flight['manifest_count']);
        $this->assertEqualsCanonicalizing(['YMML' => 2, 'YMHB' => 1], json_decode($flight['manifest_by_destination_json'], true));
        $this->assertArrayNotHasKey('manifest_json', $flight, 'no names in the every-20-seconds answer');

        $this->getJson("/flights/live/flights/{$flight['session_id']}/manifest")->assertOk()
            ->assertJsonCount(3)->assertJsonFragment(['name' => 'Ada Lovelace', 'destination' => 'YMHB']);
    }
}
