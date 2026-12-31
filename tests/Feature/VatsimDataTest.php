<?php

namespace Tests\Feature;

use App\Jobs\RecordVatsimFlights;
use App\Services\VatsimFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** What /up tells the status page about VATSIM data. */
class VatsimDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_up_says_when_flights_have_not_been_updated_from_vatsim_for_two_minutes(): void
    {
        $this->freezeSecond();
        $this->get('/up')->assertOk()->assertHeaderMissing('X-OzSystems-Degraded'); // nothing known yet: counted from now
        VatsimFeed::used();
        $last = now()->getTimestamp();

        $this->travel(120)->seconds();
        $this->get('/up')->assertOk()->assertHeaderMissing('X-OzSystems-Degraded');
        $this->travel(1)->seconds();
        $this->get('/up')->assertOk()->assertHeader('X-OzSystems-Degraded', "vatsim-data; since={$last}");

        VatsimFeed::used();
        $this->get('/up')->assertOk()->assertHeaderMissing('X-OzSystems-Degraded');
    }

    public function test_only_updating_flights_counts_as_having_vatsim_data(): void
    {
        $this->freezeSecond();
        VatsimFeed::used();
        $this->travel(5)->minutes();

        $this->mock(VatsimFeed::class)->shouldReceive('get')->once()->andThrow(new RuntimeException('VATSIM is down'));
        rescue(fn () => RecordVatsimFlights::dispatchSync(), report: false);
        $this->assertNotNull(VatsimFeed::problem());

        $this->mock(VatsimFeed::class)->shouldReceive('get')->once()->andReturn((object) ['pilots' => [], 'controllers' => []]);
        RecordVatsimFlights::dispatchSync();
        $this->assertNull(VatsimFeed::problem());
    }
}
