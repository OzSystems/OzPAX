<?php

namespace Tests\Feature;

use App\Jobs\RecalculateFlightReroutes;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class DeveloperToolsTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $roles): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => $roles, 'attributes' => array_values(array_intersect($roles, ['Developer', 'Lead Developer'])) ? ['view passenger console'] : [],
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get('/flights/past/changes')->assertRedirect('/auth/sso/login');
        $this->get('/flights/aircraft-types')->assertRedirect('/auth/sso/login');
        $this->post('/flights/past/changes/recalculate')->assertRedirect('/auth/sso/login');
        $this->post('/flights/aircraft-types/check')->assertRedirect('/auth/sso/login');
    }

    public function test_pilots_who_are_not_developers_are_refused_and_see_no_buttons(): void
    {
        Bus::fake();
        $pilot = $this->user(['Member']);

        $this->actingAs($pilot)->get('/flights/past/changes')->assertForbidden();
        $this->actingAs($pilot)->get('/flights/aircraft-types')->assertForbidden();
        $this->actingAs($pilot)->post('/flights/past/changes/recalculate')->assertForbidden();
        $this->actingAs($pilot)->post('/flights/aircraft-types/check')->assertForbidden();
        Bus::assertNotDispatchedSync(RecalculateFlightReroutes::class);

        $this->actingAs($pilot)->get('/my-stats')->assertOk()->assertDontSee('Developer tools');
    }

    public function test_developers_reach_the_tools_from_the_console(): void
    {
        Bus::fake();
        $developer = $this->user(['Developer']);

        $this->actingAs($developer)->get('/console')->assertOk()
            ->assertSee('Developer tools')
            ->assertSee(route('past-flights.changes'))
            ->assertSee(route('aircraft-types'));

        $this->actingAs($developer)->get('/flights/past/changes')->assertOk();
        $this->actingAs($developer)->get('/flights/aircraft-types')->assertOk();
        $this->actingAs($developer)->post('/flights/past/changes/recalculate')->assertRedirect('/flights/past/changes');
        Bus::assertDispatchedSync(RecalculateFlightReroutes::class);
    }

    public function test_a_suspended_developer_is_refused(): void
    {
        $developer = $this->user(['Developer']);
        $developer->active = false;

        $this->actingAs($developer)->get('/flights/aircraft-types')->assertForbidden();
    }
}
