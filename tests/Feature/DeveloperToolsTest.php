<?php

namespace Tests\Feature;

use App\Jobs\RecalculateFlightReroutes;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\InternationalDestination;
use App\Models\User;
use App\Services\InternationalDestinationRouter;
use App\Support\Access;
use App\Support\InternationalAirports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class DeveloperToolsTest extends TestCase
{
    use RefreshDatabase;

    /** A member holding these OzPAX attributes. */
    private function user(array $attributes): User
    {
        return User::fromAccount([
            'cid' => 1234567, 'active' => true, 'roles' => ['Member'], 'attributes' => $attributes,
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
        ]);
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get('/console/changes')->assertRedirect('/auth/sso/login');
        $this->get('/console/aircraft-types')->assertRedirect('/auth/sso/login');
        $this->post('/console/changes/recalculate')->assertRedirect('/auth/sso/login');
        $this->post('/console/aircraft-types/check')->assertRedirect('/auth/sso/login');
    }

    public function test_members_without_the_attributes_are_refused(): void
    {
        $pilot = $this->user([Access::VIEW_DECISIONS]);
        $flight = $this->flight('WSAP', 'YSSY', 'NZAA', 'YSSY');

        $this->actingAs($pilot)->get('/console/changes')->assertForbidden();
        $this->actingAs($pilot)->get('/console/aircraft-types')->assertForbidden();
        $this->actingAs($pilot)->post('/console/changes/recalculate', ['mode' => 'apply'])->assertForbidden();
        $this->actingAs($pilot)->post('/console/aircraft-types/check')->assertForbidden();
        $this->assertSame('NZAA', $flight->fresh()->dep);

        $this->actingAs($pilot)->get('/console/international')->assertForbidden();
        $this->actingAs($pilot)->get('/console')->assertOk()->assertDontSee(route('console.changes'));
    }

    public function test_report_holders_reach_the_reports_from_the_console_but_not_the_admin_buttons(): void
    {
        $developer = $this->user([Access::VIEW_REPORTS]);

        $this->actingAs($developer)->get('/console')->assertOk()
            ->assertSee(route('console.viability'))
            ->assertDontSee('Latest boarding locks')
            ->assertSee(route('console.changes'))
            ->assertSee(route('console.aircraft-types'));

        $this->actingAs($developer)->get('/console/changes')->assertOk();
        $this->actingAs($developer)->get('/console/aircraft-types')->assertOk();
        $this->actingAs($developer)->get('/console/international')->assertOk();
        $this->actingAs($developer)->get('/console/changes')->assertDontSee('Recalculate all flights');
        $this->actingAs($developer)->post('/console/changes/recalculate', ['mode' => 'preview'])->assertForbidden();
        $this->actingAs($developer)->post('/console/international/add')->assertForbidden();
        $this->actingAs($this->user([Access::VIEW_REPORTS, Access::ADMIN]))->post('/console/changes/recalculate', ['mode' => 'preview'])->assertRedirect('/console/changes');

        // The old addresses lead to the new ones
        $this->actingAs($developer)->get('/flights/past/changes')->assertRedirect('/console/changes');
        $this->actingAs($developer)->get('/flights/aircraft-types')->assertRedirect('/console/aircraft-types');
    }

    /**
     * Sydney, Coffs Harbour and Hervey Bay in VATPAC; Richmond (YSRI) Australian but, as on the server, not
     * flagged VATPAC; Singapore Seletar (WSAP) overseas near the WSSS hub; Auckland a hub; YXXQ a code nobody knows.
     */
    private function airports(): void
    {
        foreach ([
            ['YSSY', -33.946, 151.177, true], ['YCFS', -30.320, 153.116, true], ['YHEC', -25.319, 152.880, true],
            ['YSRI', -33.600, 150.781, false], ['WSAP', 1.417, 103.868, false], ['WSSS', 1.364, 103.992, false],
            ['NZAA', -37.008, 174.785, false], ['YXXQ', 0, 0, false],
        ] as [$icao, $lat, $lon, $vatpac]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => $vatpac]);
        }

        InternationalDestination::create(['icao' => 'WSSS']);
        InternationalDestination::create(['icao' => 'NZAA']);
    }

    private function flight(string $filedDep, string $filedArr, string $dep, string $arr): Flight
    {
        static $n = 0;
        $n++;

        return Flight::create([
            'cid' => 1000 + $n, 'callsign' => "TST{$n}", 'dep' => $dep, 'arr' => $arr, 'original_dep' => $filedDep, 'original_arr' => $filedArr,
            'logon_time' => now(), 'departed_at' => now()->subMinutes($n), 'landed_at' => now()->addHour(),
        ]);
    }

    public function test_recalculating_reroutes_only_overseas_airports_and_keeps_diversions(): void
    {
        $this->airports();
        $international = $this->flight('WSAP', 'YSSY', 'WSSS', 'YSSY');
        $diverted = $this->flight('YSSY', 'YCFS', 'YSSY', 'YHEC');
        $mistyped = $this->flight('YSSY', 'YXXQ', 'YSSY', 'YCFS');
        $australianSentOverseas = $this->flight('YSSY', 'YSRI', 'YSSY', 'NZAA');
        $staleHub = $this->flight('WSAP', 'YSSY', 'NZAA', 'YSSY');
        $developer = $this->user([Access::VIEW_REPORTS, Access::ADMIN]);

        $page = $this->actingAs($developer)->get('/console/changes')->assertOk();
        $page->assertSeeText('WSAP is outside VATPAC, so it’s rerouted to the nearest international destination: WSSS', false);
        $page->assertSeeText('Filed to YCFS, but landed at YHEC', false);
        $page->assertSeeText('YXXQ isn’t an airport we know (a mistyped code?), so the flight is recorded where it landed: YCFS.', false);
        $page->assertSeeText('Today’s rules give YSRI: YSRI is in VATPAC, so it’s kept as filed.', false);

        // A preview changes nothing, but says what it would
        $this->actingAs($developer)->post('/console/changes/recalculate', ['mode' => 'preview'])->assertRedirect('/console/changes');
        $this->assertSame('NZAA', $australianSentOverseas->fresh()->arr);
        $preview = Cache::get(RecalculateFlightReroutes::LAST_PREVIEW_KEY);
        $this->assertFalse($preview['applied']);
        $this->assertSame(2, $preview['flights_changed']);
        $this->assertEqualsCanonicalizing(
            [[$australianSentOverseas->callsign, 'arr', 'NZAA', 'YSRI', null], [$staleHub->callsign, 'dep', 'NZAA', 'WSSS', 'international']],
            array_map(fn ($r) => [$r['callsign'], $r['end'], $r['was'], $r['now'], $r['kind'] === 'kept' ? null : $r['kind']], $preview['rows']),
        );

        $this->actingAs($developer)->post('/console/changes/recalculate', ['mode' => 'apply'])->assertRedirect('/console/changes');

        $this->assertSame(['WSSS', 'YSSY'], [$international->fresh()->dep, $international->fresh()->arr]);
        $this->assertSame('YHEC', $diverted->fresh()->arr);
        $this->assertSame('YCFS', $mistyped->fresh()->arr);
        $this->assertSame('YSRI', $australianSentOverseas->fresh()->arr);
        $this->assertSame('WSSS', $staleHub->fresh()->dep);
        $this->assertTrue(Cache::get(RecalculateFlightReroutes::LAST_RUN_KEY)['applied']);

        // Run again: nothing left to change
        $job = new RecalculateFlightReroutes(false);
        app()->call([$job, 'handle']);
        $this->assertSame(0, $job->report['flights_changed']);
    }

    public function test_an_australian_code_is_never_rerouted_overseas(): void
    {
        $this->airports();

        $this->assertSame('YSRI', (new InternationalDestinationRouter)->reroute('YSRI', ['YSRI' => ['lat' => -33.6, 'lon' => 150.781]]));
        $this->assertSame('WSSS', (new InternationalDestinationRouter)->reroute('WSAP', ['WSAP' => ['lat' => 1.417, 'lon' => 103.868]]));
    }

    public function test_the_international_page_lists_and_maps_destinations_and_adds_the_rest(): void
    {
        $this->airports();
        // Port Moresby, as if flagged VATPAC here: never added
        Airport::create(['icao' => 'AYPY', 'name' => 'Port Moresby', 'lat' => -9.443, 'lon' => 147.22, 'is_vatpac' => true]);
        $this->flight('WSAP', 'YSSY', 'WSSS', 'YSSY');
        $developer = $this->user([Access::VIEW_REPORTS, Access::ADMIN]);
        $listed = count(InternationalAirports::LIST);

        $this->actingAs($developer)->get('/console/international')->assertOk()
            ->assertSee('intl-map')
            ->assertSeeText('NZCH · Christchurch')
            ->assertSeeText('On the list, not added yet')
            ->assertSeeText('Add '.($listed - 3).' airports');

        $this->actingAs($this->user([Access::VIEW_REPORTS]))->post('/console/international/add')->assertForbidden();
        $this->assertSame(2, InternationalDestination::count());

        $this->actingAs($developer)->post('/console/international/add')->assertRedirect('/console/international');

        $this->assertSame($listed - 1, InternationalDestination::count());
        $this->assertFalse(InternationalDestination::where('icao', 'AYPY')->exists());
        // A new airport row with the list's position; an existing one left as it was
        $this->assertEqualsWithDelta(-43.489, (float) Airport::where('icao', 'NZCH')->value('lat'), 0.01);
        $this->assertSame('WSSS', Airport::where('icao', 'WSSS')->value('name'));

        $this->actingAs($developer)->get('/console/international')->assertOk()->assertDontSeeText('On the list, not added yet');
    }

    public function test_a_suspended_developer_is_refused(): void
    {
        $developer = $this->user([Access::VIEW_REPORTS]);
        $developer->active = false;

        $this->actingAs($developer)->get('/console/aircraft-types')->assertForbidden();
    }
}
