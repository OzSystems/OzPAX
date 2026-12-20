<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Page visits for the console: once per browser per page per hour.
 */
class PageVisitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 09:20:00');
    }

    public function test_a_browser_counts_once_per_page_per_hour(): void
    {
        $this->get('/flights/live')->assertOk()->assertCookie('ozpax_seen_live');
        $this->assertSame(1, $this->visits('live'));

        // A different browser (no cookie) is another visit
        $this->get('/flights/live')->assertOk();
        $this->assertSame(2, $this->visits('live'));

        // Same browser within the hour, cookie still set: not counted again (withCookie sticks for the rest
        // of the test, so this comes last)
        $this->withCookie('ozpax_seen_live', '1')->get('/flights/live')->assertOk();
        $this->assertSame(2, $this->visits('live'));

        // Another page has its own count
        $this->get('/flights/heatmap')->assertOk();
        $this->assertSame(1, $this->visits('heatmap'));
    }

    public function test_crawlers_and_redirects_are_not_counted(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1)')->get('/flights/live')->assertOk();
        $this->get('/dashboard/stats')->assertRedirect();

        $this->assertSame(0, (int) DB::table('page_visits')->sum('visits'));
    }

    public function test_the_console_shows_the_counts(): void
    {
        $this->get('/flights/past');

        $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/visits')->assertOk()
            ->assertSee('All history map')
            ->assertSee('Page visits');

        $this->actingAs($this->user([]))->get('/console/visits')->assertForbidden();
    }

    private function visits(string $page): int
    {
        return (int) DB::table('page_visits')->where('page', $page)->sum('visits');
    }

    private function user(array $attributes): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => ['Member'], 'attributes' => $attributes,
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }
}
