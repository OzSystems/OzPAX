<?php

namespace Tests\Feature;

use App\Jobs\GeneratePassengerItineraries;
use App\Jobs\ReclassifyVatpacAirports;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Models\PassengerName;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class AdminToolsTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTES = ['/admin/itineraries/clear', '/admin/itineraries/generate', '/admin/airports/reclassify'];

    /** A member holding these OzPAX attributes, or a Lead Developer (who holds them all) with no attributes given. */
    private function user(array $attributes = [], array $roles = ['Member']): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => $roles, 'attributes' => $attributes,
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }

    private function lead(): User
    {
        return $this->user([], ['Lead Developer']);
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        foreach (self::ROUTES as $route) {
            $this->post($route)->assertRedirect('/auth/sso/login');
        }
    }

    public function test_without_the_admin_attribute_the_buttons_are_refused_and_hidden(): void
    {
        Bus::fake();
        $viewer = $this->user([Access::VIEW_DECISIONS, Access::VIEW_REPORTS], ['Developer']);

        foreach (self::ROUTES as $route) {
            $this->actingAs($viewer)->post($route)->assertForbidden();
        }
        Bus::assertNothingDispatched();

        $this->actingAs($viewer)->get('/console')->assertOk()
            ->assertSee('aria-label="Reports"', false)
            ->assertDontSee('Admin tools');
    }

    public function test_the_admin_attribute_alone_opens_the_console_with_just_its_buttons(): void
    {
        $this->actingAs($this->user([Access::ADMIN]))->get('/console')->assertOk()
            ->assertSee('Admin tools')
            ->assertSee(route('admin.itineraries.clear'))
            ->assertDontSee('aria-label="Reports"', false)
            ->assertDontSee('Latest boarding locks');
    }

    public function test_lead_developers_hold_everything(): void
    {
        $this->actingAs($this->lead())->get('/console')->assertOk()
            ->assertSee('aria-label="Reports"', false)
            ->assertSee('Latest boarding locks')
            ->assertSee('Admin tools')
            ->assertSee(route('admin.itineraries.clear'))
            ->assertSee(route('admin.itineraries.generate'))
            ->assertSee(route('admin.airports.reclassify'))
            ->assertSee(route('admin.passengers.purge'));

        $this->actingAs($this->lead())->get('/dashboard/stats')->assertOk()->assertDontSee('Admin tools');
    }

    public function test_a_suspended_lead_developer_is_refused(): void
    {
        $lead = $this->lead();
        $lead->active = false;

        $this->actingAs($lead)->post('/admin/itineraries/clear')->assertForbidden();
    }

    public function test_the_jobs_run_from_the_buttons(): void
    {
        Bus::fake();
        $lead = $this->user([Access::ADMIN]);

        $this->actingAs($lead)->post('/admin/itineraries/generate')->assertRedirect('/console');
        Bus::assertDispatchedSync(GeneratePassengerItineraries::class);

        $this->actingAs($lead)->post('/admin/airports/reclassify')->assertRedirect('/console');
        Bus::assertDispatchedSync(ReclassifyVatpacAirports::class);
    }

    public function test_clearing_ends_every_itinerary_under_way_but_keeps_flown_legs(): void
    {
        $waiting = $this->passenger('waiting');
        $boarded = $this->passenger('boarded');
        $flown = $this->passenger('waiting');
        PassengerFlightHistory::create(['passenger_id' => $flown->id, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YMML', 'landed_at' => now()]);
        $completed = $this->passenger('completed', inUse: false);

        $this->actingAs($this->user([Access::ADMIN]))->post('/admin/itineraries/clear')
            ->assertRedirect('/console')
            ->assertSessionHas('success', 'Cleared 3 itineraries (1 had already flown, so they are kept as cancelled for the stats).');

        $this->assertNull($waiting->fresh());
        $this->assertNull($boarded->fresh());
        $this->assertSame('cancelled', $flown->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame(1, PassengerFlightHistory::count());
        $this->assertSame(0, Passenger::whereNotIn('status', Passenger::ENDED_STATUSES)->count());
    }

    private function passenger(string $status, bool $inUse = true): Passenger
    {
        $name = PassengerName::create(['full_name' => 'Pax Test', 'in_use' => $inUse]);

        return Passenger::create([
            'name_id' => $name->id, 'origin_icao' => 'YSSY', 'destination_icao' => 'YMML', 'current_icao' => 'YSSY',
            'status' => $status, 'boarded_flight_session_id' => $status === 'boarded' ? 99 : null,
            'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
    }
}
