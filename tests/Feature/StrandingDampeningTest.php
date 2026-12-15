<?php

namespace Tests\Feature;

use App\Jobs\GeneratePassengerItineraries;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * How much an airport is held back as an origin for stranding passengers: relative to how many it moves.
 */
class StrandingDampeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 09:00:00');
        config(['passengers.stranding_dampening_window_days' => 14, 'passengers.stranding_dampening_prior' => 20]);
    }

    public function test_a_busy_hub_stranding_a_few_is_barely_held_back(): void
    {
        $this->stranded('YSSY', 5);
        $this->flownOut('YSSY', 975);

        // 5 of 1000 (975 flown + 5 stranded + 20 prior)
        $this->assertEqualsWithDelta(0.995, $this->dampening()['YSSY'], 0.0001);
    }

    public function test_an_airport_stranding_most_of_its_passengers_is_held_back_hard(): void
    {
        $this->stranded('YPPH', 300);
        $this->flownOut('YPPH', 80);

        // 300 of 400
        $this->assertEqualsWithDelta(0.25, $this->dampening()['YPPH'], 0.0001);
    }

    public function test_the_floor_is_a_tenth(): void
    {
        $this->stranded('YPKG', 1000);

        $this->assertSame(0.1, $this->dampening()['YPKG']);
    }

    public function test_a_few_strandings_at_a_quiet_field_are_forgiven(): void
    {
        $this->stranded('YMAY', 5);

        // 5 of 25, not 5 of 5
        $this->assertEqualsWithDelta(0.8, $this->dampening()['YMAY'], 0.0001);
    }

    public function test_only_recent_strandings_and_departures_count(): void
    {
        $this->stranded('YSSY', 50, daysAgo: 20);
        $this->stranded('YMML', 20);
        $this->flownOut('YMML', 1000, daysAgo: 20);

        $dampening = $this->dampening();

        $this->assertArrayNotHasKey('YSSY', $dampening);
        $this->assertEqualsWithDelta(0.5, $dampening['YMML'], 0.0001);
    }

    /** @return array<string, float> */
    private function dampening(): array
    {
        return (fn () => $this->strandingDampening(now()))->call(new GeneratePassengerItineraries);
    }

    private function stranded(string $icao, int $count, int $daysAgo = 1): void
    {
        $at = now()->subDays($daysAgo);
        $row = ['origin_icao' => $icao, 'destination_icao' => 'YBBN', 'current_icao' => $icao, 'status' => 'stranded', 'generated_at' => $at, 'last_movement_at' => $at, 'created_at' => $at, 'updated_at' => $at];

        foreach (array_chunk(array_fill(0, $count, $row), 500) as $rows) {
            DB::table('passengers')->insert($rows);
        }
    }

    private function flownOut(string $icao, int $count, int $daysAgo = 1): void
    {
        $passenger = Passenger::create(['origin_icao' => 'YBBN', 'destination_icao' => 'YBBN', 'current_icao' => 'YBBN', 'status' => 'completed']);
        $at = now()->subDays($daysAgo);
        $row = ['passenger_id' => $passenger->id, 'callsign' => 'QFA1', 'dep' => $icao, 'arr' => 'YBBN', 'departed_at' => $at, 'landed_at' => $at, 'created_at' => $at, 'updated_at' => $at];

        foreach (array_chunk(array_fill(0, $count, $row), 500) as $rows) {
            PassengerFlightHistory::insert($rows);
        }
    }
}
