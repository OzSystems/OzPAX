<?php

namespace Tests\Feature;

use App\Jobs\CalculateAirportTiers;
use App\Jobs\RecordVatsimFlights;
use App\Models\ActivityLog;
use App\Models\Airport;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
    }

    public function test_a_tier_recalculation_records_which_airports_changed_tier(): void
    {
        Airport::create(['icao' => 'YSSY', 'name' => 'Sydney', 'lat' => -33.9, 'lon' => 151.1, 'is_vatpac' => true, 'tier' => 1]);
        Airport::create(['icao' => 'YSCB', 'name' => 'Canberra', 'lat' => -35.3, 'lon' => 149.1, 'is_vatpac' => true, 'tier' => 5]);
        Airport::create(['icao' => 'YMAY', 'name' => 'Albury', 'lat' => -36.0, 'lon' => 146.9, 'is_vatpac' => true, 'tier' => 4, 'movements_8w' => 30]);

        // 120 Sydney-Canberra flights: Canberra up to tier 3; Albury had no movements, so down to tier 5
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $at = now()->subDays(1 + $i % 30);
            $rows[] = ['cid' => 1000 + $i, 'callsign' => "T{$i}", 'dep' => 'YSSY', 'arr' => 'YSCB', 'logon_time' => $at, 'departed_at' => $at, 'landed_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        }
        DB::table('flights')->insert($rows);

        (new CalculateAirportTiers)->handle();

        $entry = ActivityLog::where('source', 'CalculateAirportTiers')->sole();
        $this->assertStringContainsString('2 changed tier: 1 up, 1 down.', $entry->message);
        $this->assertSame([['YSCB', 5, 3], ['YMAY', 4, 5]], array_map(fn ($c) => [$c['icao'], $c['from'], $c['to']], $entry->data['tier_changes']));

        // Run again: nothing changes, nothing listed
        (new CalculateAirportTiers)->handle();
        $this->assertStringContainsString('No airport changed tier.', ActivityLog::where('source', 'CalculateAirportTiers')->latest('id')->first()->message);

        $page = $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/activity?view=tiers')->assertOk()
            ->assertSeeText('2 airport(s) changed tier')
            ->assertSeeText('Canberra');
        $this->assertCount(1, $page->viewData('entries'));
    }

    public function test_the_page_shows_generation_runs_and_job_health_to_report_holders_only(): void
    {
        ActivityLog::record('GeneratePassengerItineraries', 'Generated 42 passengers.', ['generated' => 42, 'by_tier' => [1 => 30, 2 => 12, 3 => 0, 4 => 0, 5 => 0]]);
        ActivityLog::record('RandomUserNameProvider', 'Failed to fetch names - timeout', [], 'error');
        ActivityLog::record('AirlabsClient', 'Failed to fetch airport data for YXXX', [], 'error'); // no longer used, so not shown
        Cache::put(RecordVatsimFlights::LAST_RUN_KEY, now()->subSeconds(20)->toIso8601String());

        $this->get('/console/activity')->assertRedirect();
        $this->actingAs($this->user([Access::VIEW_DECISIONS]))->get('/console/activity')->assertForbidden();

        $page = $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/activity')->assertOk();
        $page->assertSeeText('Generated 42 passengers.')->assertSeeText('T1 30 · T2 12')->assertSeeText('timeout')
            ->assertSeeText('Reads the VATSIM feed')->assertSeeText('On time')->assertSeeText('Not seen')
            ->assertDontSeeText('AirlabsClient')->assertSeeText('1 warning(s) or error(s)');

        $listed = fn (string $query) => $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/activity?'.$query)->assertOk()->viewData('entries')->pluck('source')->all();
        $this->assertSame(['RandomUserNameProvider'], $listed('view=problems'));
        $this->assertSame(['GeneratePassengerItineraries'], $listed('view=generation'));
        $this->assertSame(['RandomUserNameProvider'], $listed('source=RandomUserNameProvider'));
    }

    public function test_runs_come_from_the_schedule_and_late_means_not_reported_since_last_due(): void
    {
        Carbon::setTestNow('2026-12-21 10:40:00');
        // Generation is due hourly at :21: reported at 10:22, on time
        ActivityLog::record('GeneratePassengerItineraries', 'Generated 1 passenger.');
        ActivityLog::query()->update(['created_at' => '2026-12-21 10:22:00']);
        // Events every 15 minutes: last reported at 10:01, so it missed 10:15 and 10:30
        ActivityLog::record('GenerateEventPassengers', 'old');
        ActivityLog::where('source', 'GenerateEventPassengers')->update(['created_at' => '2026-12-21 10:01:00']);
        // The tiers job threw on its last run
        ActivityLog::record('CalculateAirportTiers', 'Failed: boom', [], 'error');

        $page = $this->actingAs($this->user([Access::VIEW_REPORTS]))->get('/console/activity')->assertOk();
        $health = collect($page->viewData('health'))->keyBy('source');

        $this->assertSame('hourly at :21', $health['GeneratePassengerItineraries']['every']);
        $this->assertFalse($health['GeneratePassengerItineraries']['late']);
        $this->assertSame('2026-12-21 11:21', $health['GeneratePassengerItineraries']['next']->format('Y-m-d H:i'));
        $this->assertSame('every 15 minutes', $health['GenerateEventPassengers']['every']);
        $this->assertTrue($health['GenerateEventPassengers']['late']);
        $this->assertSame('daily at 21:00', $health['PurgeUnflownPassengers']['every']);
        $this->assertSame('every 15 seconds', $health['RecordVatsimFlights']['every']);
        $this->assertFalse($health['model:prune']['reports']);
        $this->assertSame('daily at 03:30', $health['model:prune']['every']);
        $page->assertSeeText('Failed')->assertSeeText("Doesn't report here", false);
    }

    public function test_a_failure_shows_until_the_feed_is_read_again(): void
    {
        $reader = $this->user([Access::VIEW_REPORTS]);
        $feed = fn ($page) => $page->viewData('health')['RecordVatsimFlights|* * * * *'];

        // Read, and then a run that failed
        Cache::put(RecordVatsimFlights::LAST_RUN_KEY, now()->subSeconds(15)->toIso8601String());
        ActivityLog::record('RecordVatsimFlights', 'Failed: could not connect', [], 'error');

        $page = $this->actingAs($reader)->get('/console/activity')->assertOk()->assertSeeText('could not connect')->assertDontSeeText('old error');
        $this->assertTrue($feed($page)['failed']);

        // Read again since: on time, with the error marked as an old one
        Carbon::setTestNow(now()->addMinutes(10));
        Cache::put(RecordVatsimFlights::LAST_RUN_KEY, now()->subSeconds(5)->toIso8601String());

        $page = $this->actingAs($reader)->get('/console/activity')->assertOk()->assertSeeText('old error, 10 minutes ago')->assertSeeText('On time');
        $this->assertFalse($feed($page)['failed']);
        $this->assertFalse($feed($page)['late']);
    }

    public function test_a_code_filed_as_digits_is_still_compared_as_text(): void
    {
        Airport::create(['icao' => 'YSSY', 'name' => 'Sydney', 'lat' => -33.9, 'lon' => 151.1, 'is_vatpac' => true, 'tier' => 1]);
        Airport::create(['icao' => 'YMAY', 'name' => 'Albury', 'lat' => -36.0, 'lon' => 146.9, 'is_vatpac' => true, 'tier' => 4, 'movements_8w' => 30]);
        // A pilot filed 1630 as their departure: PHP makes that array key a number
        DB::table('flights')->insert(['cid' => 1, 'callsign' => 'X', 'dep' => '1630', 'arr' => 'YSSY', 'logon_time' => now()->subDay(), 'departed_at' => now()->subDay(), 'landed_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);

        $bindings = [];
        DB::listen(function ($query) use (&$bindings) {
            if (str_contains($query->sql, '`icao`') || str_contains($query->sql, '"icao"')) {
                $bindings = [...$bindings, ...$query->bindings];
            }
        });

        (new CalculateAirportTiers)->handle();

        // MySQL refuses to update when icao is compared with a number, so every code must go as text
        $this->assertContains('1630', $bindings);
        $this->assertNotContains(1630, $bindings, '', false, true);
        $this->assertSame(5, Airport::where('icao', 'YMAY')->value('tier'));
    }

    public function test_old_lines_are_pruned(): void
    {
        ActivityLog::record('SyncAirports', 'old');
        ActivityLog::query()->update(['created_at' => now()->subDays(config('passengers.activity_log_days') + 1)]);
        ActivityLog::record('SyncAirports', 'new');

        $this->artisan('model:prune', ['--model' => [ActivityLog::class]])->assertSuccessful();

        $this->assertSame(['new'], ActivityLog::pluck('message')->all());
    }

    private function user(array $attributes): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => ['Member'], 'attributes' => $attributes,
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }
}
