<?php

namespace Tests\Feature;

use App\Jobs\ExpireStrandedPassengers;
use App\Jobs\GenerateEventPassengers;
use App\Jobs\GeneratePassengerItineraries;
use App\Models\ActivityLog;
use App\Models\Airport;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Models\PassengerName;
use App\Models\VatsimEvent;
use App\Services\EventTrips;
use App\Services\InternationalDestinationRouter;
use App\Services\PassengerBoardingEngine;
use App\Services\TrafficGraphService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Passengers for VATSIM events: which trips an event gets, when they appear, board and are cancelled, and how they
 * share seats with everyone else.
 */
class EventPassengersTest extends TestCase
{
    use RefreshDatabase;

    /** icao => [lat, lon, tier] */
    private const AIRPORTS = [
        'YSSY' => [-33.946, 151.177, 1],
        'YMML' => [-37.669, 144.841, 1],
        'YSCB' => [-35.307, 149.195, 2],
        'YBBN' => [-27.384, 153.117, 1],
        'YPAD' => [-34.945, 138.531, 2],
        'YMHB' => [-42.836, 147.510, 2],
        'YBCG' => [-28.164, 153.505, 2],
        'YPPH' => [-31.940, 115.967, 1],
        'YSBK' => [-33.924, 150.988, 3], // 9nm from YSSY
    ];

    private int $flightSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 00:23:00');

        config(['cache.stores.file.path' => storage_path('framework/testing/cache')]);
        Cache::store('file')->flush();

        foreach (self::AIRPORTS as $icao => [$lat, $lon, $tier]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true, 'tier' => $tier, 'movements_8w' => 100]);
        }

        PassengerName::forceCreate(['full_name' => 'Ada Lovelace']);

        // A 3-hour event: targets as configured, unscaled
        config(['passengers.events.trip_target_by_tier' => [1 => 30, 2 => 20, 3 => 12, 4 => 6, 5 => 6]]);
    }

    public function test_listed_routes_are_flown_exactly_as_listed_and_one_way_when_listed_one_way(): void
    {
        $trips = $this->trips(['YSSY', 'YMML', 'YSCB'], [
            ['departure' => 'YSSY', 'arrival' => 'YMML', 'route' => 'DCT TESAT H65 LEECE Q29 ML DCT'],
            ['departure' => 'YMML', 'arrival' => 'YSSY', 'route' => 'DCT ML H129 DOSEL Y59 RIVET DCT'],
            ['departure' => 'YSSY', 'arrival' => 'YSCB', 'route' => 'DCT TESAT H65 CB DCT'],
        ]);

        $this->assertSame(['YSSY>YMML', 'YMML>YSSY', 'YSSY>YSCB'], $this->pairs($trips));
        $this->assertSame('DCT TESAT H65 LEECE Q29 ML DCT', $trips[0]['route']);
        $this->assertSame([30, 30, 20], array_column($trips, 'target'), 'by the quieter airport\'s tier');
    }

    public function test_two_airports_go_both_ways_and_three_go_every_way(): void
    {
        $this->assertSame(['YSSY>YMML', 'YMML>YSSY'], $this->pairs($this->trips(['YSSY', 'YMML'])));
        $this->assertCount(6, $this->trips(['YSSY', 'YMML', 'YSCB']));
    }

    public function test_more_airports_than_the_limit_only_go_to_and_from_the_busiest(): void
    {
        config(['passengers.events.max_all_pairs_airports' => 3]);
        Airport::where('icao', 'YBBN')->update(['movements_8w' => 900]);

        $pairs = $this->pairs($this->trips(['YSSY', 'YMML', 'YBBN', 'YPAD']));

        $this->assertSame(['YBBN>YSSY', 'YSSY>YBBN', 'YBBN>YMML', 'YMML>YBBN', 'YBBN>YPAD', 'YPAD>YBBN'], $pairs);
    }

    public function test_one_airport_goes_out_and_in_along_its_busiest_routes(): void
    {
        config(['passengers.min_direct_flights' => 5]);
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YBBN', 'YSSY', 10);
        $this->flights('YSSY', 'YPAD', 2); // too rarely flown

        $this->assertSame(['YSSY>YMML', 'YBBN>YSSY'], $this->pairs($this->trips(['YSSY'])));
    }

    public function test_pairs_too_close_unknown_airports_and_overseas_origins_are_dropped(): void
    {
        Airport::create(['icao' => 'NZAA', 'name' => 'Auckland', 'lat' => -37.008, 'lon' => 174.792, 'is_vatpac' => false, 'tier' => 5]);
        DB::table('international_destinations')->insert(['icao' => 'NZAA', 'created_at' => now(), 'updated_at' => now()]);

        $pairs = $this->pairs($this->trips(['YSSY', 'YSBK', 'NZAA', 'ZZZZ']));

        $this->assertSame(['YSSY>NZAA', 'YSBK>NZAA'], $pairs, 'YSSY-YSBK is too short, NZAA can only be flown to, ZZZZ is unknown');
    }

    public function test_the_feed_is_read_as_ozserver_reads_it(): void
    {
        $this->fakeFeed([
            $this->milkRun(),
            ['id' => 2, 'type' => 'Event', 'name' => 'Someone else\'s', 'organisers' => [['division' => 'USA']], 'airports' => [['icao' => 'YSSY']], 'routes' => [], 'start_time' => '2026-12-21T07:00:00Z', 'end_time' => '2026-12-21T09:00:00Z'],
            ['id' => 3, 'type' => 'Controller Examination', 'name' => 'C1 exam', 'organisers' => [['division' => 'PAC']], 'airports' => [['icao' => 'YSSY']], 'routes' => [], 'start_time' => '2026-12-21T07:00:00Z', 'end_time' => '2026-12-21T09:00:00Z'],
        ]);

        $this->runJob();

        $this->assertSame([22063], VatsimEvent::pluck('id')->all());
        $this->assertCount(6, VatsimEvent::find(22063)->trips);
    }

    public function test_passengers_appear_six_hours_before_and_build_up_every_fifteen_minutes(): void
    {
        $this->fakeFeed([$this->milkRun()]); // 07:00-11:00Z, so each trip's target is 40 or 27 (4 hours)
        $total = fn () => Passenger::whereNotNull('vatsim_event_id')->count();

        Carbon::setTestNow('2026-12-21 00:45:00');
        $this->runJob();
        $this->assertSame(0, $total(), 'not before 6 hours out');
        $target = array_sum(array_column(VatsimEvent::find(22063)->trips, 'target'));
        $this->assertSame(40 + 40 + 27 + 27 + 27 + 27, $target);

        // 22 steps of 15 minutes from 01:00 to boarding at 06:30
        Carbon::setTestNow('2026-12-21 01:00:00');
        $this->runJob();
        $first = $total();
        $this->assertGreaterThan(0, $first);
        $this->assertLessThanOrEqual(6 * (int) ceil(40 / 22), $first, 'one step of 22');

        Carbon::setTestNow('2026-12-21 01:15:00');
        $this->runJob();
        $this->assertGreaterThan($first, $total());

        Carbon::setTestNow('2026-12-21 06:15:00');
        $this->runJob();
        $this->assertSame($target, $total(), 'all of it by the time boarding opens');

        Carbon::setTestNow('2026-12-21 07:15:00');
        $this->runJob();
        $this->assertSame($target, $total(), 'nobody has left, so nothing to replace');

        $p = Passenger::whereNotNull('vatsim_event_id')->first();
        $this->assertSame('2026-12-21 06:30:00', $p->boardable_from->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-21 17:00:00', $p->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_they_board_from_thirty_minutes_before_until_six_hours_after(): void
    {
        $event = $this->event();
        $passenger = $this->eventPassenger($event, 'YMML');

        Carbon::setTestNow('2026-12-21 06:29:00');
        $this->lockBoarding('YMML');
        $this->assertSame('waiting', $passenger->fresh()->status, 'not before boarding opens');

        Carbon::setTestNow('2026-12-21 06:31:00');
        $session = $this->lockBoarding('YMML');
        $this->assertSame($session->id, $passenger->fresh()->boarded_flight_session_id);
        $this->assertSame('2026-12-21 17:00:00', $passenger->fresh()->expires_at->format('Y-m-d H:i:s'), 'keeps their event\'s end');

        $late = $this->eventPassenger($event, 'YMML');
        Carbon::setTestNow('2026-12-21 17:01:00');
        $this->lockBoarding('YMML');
        $this->assertSame('waiting', $late->fresh()->status, 'not after the window closes');
    }

    public function test_they_are_cancelled_six_hours_after_the_end_unless_in_the_air(): void
    {
        $this->fakeFeed([]);
        $event = $this->event();
        $waiting = $this->eventPassenger($event, 'YMML');
        $flying = $this->eventPassenger($event, 'YMML');
        $flying->update(['status' => 'boarded']);

        Carbon::setTestNow('2026-12-21 16:59:00');
        $this->runJob();
        $this->assertSame('waiting', $waiting->fresh()->status);

        Carbon::setTestNow('2026-12-21 17:23:00');
        $this->runJob();
        $this->assertSame('cancelled', $waiting->fresh()->status);
        $this->assertSame('boarded', $flying->fresh()->status);
    }

    public function test_a_disconnect_puts_them_back_with_their_event_end_kept(): void
    {
        $event = $this->event();
        $passenger = $this->eventPassenger($event, 'YMML');
        Carbon::setTestNow('2026-12-21 07:00:00');
        $session = $this->lockBoarding('YMML');

        app(PassengerBoardingEngine::class)->handleDisconnect($session);

        $passenger->refresh();
        $this->assertSame('waiting', $passenger->status);
        $this->assertSame('2026-12-21 17:00:00', $passenger->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_older_regular_passengers_board_first_then_event_passengers_fill_the_rest(): void
    {
        $event = $this->event();
        Carbon::setTestNow('2026-12-21 07:00:00');

        // 100 regular passengers waiting since yesterday, 400 event passengers since this morning: 150 seats
        $regular = collect(range(1, 100))->map(fn () => $this->regularPassenger('YMML', now()->subDay()));
        $events = collect(range(1, 400))->map(fn ($i) => $this->eventPassenger($event, 'YMML', now()->subHours(6)->addSeconds($i)));

        $this->lockBoarding('YMML');

        $this->assertSame(100, Passenger::whereIn('id', $regular->pluck('id'))->where('status', 'boarded')->count());
        $boardedEvent = Passenger::whereIn('id', $events->pluck('id'))->where('status', 'boarded')->pluck('id');
        $this->assertCount(50, $boardedEvent);
        $this->assertSame($events->take(50)->pluck('id')->all(), $boardedEvent->sort()->values()->all(), 'the longest waiting of them');
    }

    public function test_a_regular_passenger_who_has_waited_less_boards_after_the_event_passengers(): void
    {
        $event = $this->event();
        Carbon::setTestNow('2026-12-21 07:00:00');

        $events = collect(range(1, 150))->map(fn () => $this->eventPassenger($event, 'YMML', now()->subHours(6)));
        $newcomer = $this->regularPassenger('YMML', now()->subMinutes(5));

        $this->lockBoarding('YMML');

        $this->assertSame(150, Passenger::whereIn('id', $events->pluck('id'))->where('status', 'boarded')->count());
        $this->assertSame('waiting', $newcomer->fresh()->status);
    }

    public function test_event_passengers_go_ahead_of_regular_connecting_passengers_and_never_connect(): void
    {
        $this->flights('YSSY', 'YMML', 20);
        $this->flights('YMML', 'YMHB', 20);
        $event = $this->event();
        Carbon::setTestNow('2026-12-21 07:00:00');

        $connecting = $this->regularPassenger('YMHB', now()->subDay());
        $events = collect(range(1, 150))->map(fn () => $this->eventPassenger($event, 'YMML', now()->subHour()));
        $eventToHobart = $this->eventPassenger($event, 'YMHB');

        $this->lockBoarding('YMML');

        $this->assertSame(150, Passenger::whereIn('id', $events->pluck('id'))->where('status', 'boarded')->count());
        $this->assertSame('waiting', $connecting->fresh()->status, 'seats went to event passengers first');
        $this->assertSame('waiting', $eventToHobart->fresh()->status, 'event passengers only fly direct');
    }

    public function test_the_normal_jobs_leave_event_passengers_alone(): void
    {
        $event = $this->event();
        $passenger = $this->eventPassenger($event, 'YMML'); // YSSY-YMML has never been flown

        app(ExpireStrandedPassengers::class)->handle(app(TrafficGraphService::class), app(PassengerBoardingEngine::class));
        $this->assertSame('waiting', $passenger->fresh()->status, 'not stranded for having no route history');

        // A full YSSY by its tier cap, but all event passengers: regular generation still has room there
        config(['passengers.tier_caps' => [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1], 'passengers.global_cap' => 1, 'passengers.daily_generation_target' => 50]);
        $this->flights('YSSY', 'YMML', 20);
        dispatch_sync(new GeneratePassengerItineraries);

        $this->assertSame(1, Passenger::whereNull('vatsim_event_id')->count());
    }

    public function test_an_event_called_off_before_it_starts_cancels_its_passengers_and_an_empty_feed_changes_nothing(): void
    {
        $event = $this->event();
        $passenger = $this->eventPassenger($event, 'YMML');

        $this->fakeFeed([]);
        $this->runJob();
        $this->assertNull($event->fresh()->cancelled_at, 'an empty feed is as likely a fault');

        Http::swap(new Factory);
        $this->fakeFeed([['id' => 999] + $this->milkRun()]);
        $this->runJob();

        $this->assertNotNull($event->fresh()->cancelled_at);
        $this->assertSame('cancelled', $passenger->fresh()->status);
    }

    public function test_the_live_map_shows_each_event_and_what_is_left(): void
    {
        $this->fakeFeed([$this->milkRun()]);
        Carbon::setTestNow('2026-12-21 06:23:00');
        $this->runJob();

        // Five flew Sydney to Melbourne
        foreach (Passenger::whereNotNull('vatsim_event_id')->where('destination_icao', 'YMML')->where('current_icao', 'YSSY')->limit(5)->get() as $p) {
            $p->update(['status' => 'completed', 'current_icao' => 'YMML', 'origin_icao' => 'YMML']);
            PassengerFlightHistory::create(['passenger_id' => $p->id, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YMML', 'departed_at' => now(), 'landed_at' => now()]);
        }

        $event = $this->getJson('/flights/live/events')->assertOk()->json('events.0');

        $this->assertSame('Milk Run Monday', $event['name']);
        $this->assertSame('building', $event['phase']);
        $sydneyMelbourne = collect($event['trips'])->firstWhere(fn ($t) => $t['dep'] === 'YSSY' && $t['arr'] === 'YMML');
        $this->assertSame(5, $sydneyMelbourne['completed']);
        $this->assertSame($sydneyMelbourne['target'] - 5, $sydneyMelbourne['waiting']);
        $this->assertSame('DCT TESAT H65 LEECE Q29 ML DCT', $sydneyMelbourne['route']);
        $this->assertSame($event['totals']['target'] - 5, $event['totals']['waiting']);
        $this->assertSame(5, $event['totals']['completed']);

        $this->assertStringContainsString('Milk Run Monday: made', ActivityLog::where('source', 'GenerateEventPassengers')->latest('id')->value('message'));
    }

    public function test_a_one_airport_events_trips_hold_when_traffic_shifts_and_follow_new_targets(): void
    {
        config(['passengers.min_direct_flights' => 5, 'passengers.events.single_airport_routes' => 1]);
        $this->flights('YSSY', 'YMML', 20);
        $sydneySaturday = ['id' => 77, 'type' => 'Event', 'name' => 'Sydney Saturday', 'organisers' => [['division' => 'PAC']],
            'airports' => [['icao' => 'YSSY']], 'routes' => [], 'start_time' => '2026-12-21T07:00:00Z', 'end_time' => '2026-12-21T10:00:00Z'];
        $this->fakeFeed([$sydneySaturday]);

        Carbon::setTestNow('2026-12-21 03:23:00');
        $this->runJob();
        $this->assertSame(['YSSY>YMML'], $this->pairs(VatsimEvent::find(77)->trips));
        $made = Passenger::where('vatsim_event_id', 77)->where('status', 'waiting')->count();
        $this->assertGreaterThan(0, $made);

        // YBBN overtakes YMML as Sydney's busiest route, and the targets are raised
        $this->flights('YSSY', 'YBBN', 40);
        config(['passengers.events.trip_target_by_tier' => [1 => 60, 2 => 40, 3 => 24, 4 => 12, 5 => 12]]);
        Cache::store('file')->flush();
        Carbon::setTestNow('2026-12-21 04:23:00');
        $this->runJob();

        $event = VatsimEvent::find(77);
        $this->assertSame(['YSSY>YMML'], $this->pairs($event->trips), 'the same trips');
        $this->assertSame(60, $event->trips[0]['target'], 'on the new target');
        $this->assertSame(0, Passenger::where('vatsim_event_id', 77)->where('status', 'cancelled')->count());
    }

    public function test_an_event_called_off_and_listed_again_fills_up_again(): void
    {
        Carbon::setTestNow('2026-12-21 06:23:00');
        $this->fakeFeed([$this->milkRun()]);
        $this->runJob();
        $full = Passenger::where('vatsim_event_id', 22063)->count();

        Http::swap(new Factory);
        $this->fakeFeed([['id' => 999] + $this->milkRun()]);
        $this->runJob();
        $this->assertSame($full, Passenger::where('vatsim_event_id', 22063)->where('status', 'cancelled')->count());

        Http::swap(new Factory);
        $this->fakeFeed([$this->milkRun()]);
        $this->runJob();

        $this->assertNull(VatsimEvent::find(22063)->cancelled_at);
        $this->assertSame($full, Passenger::where('vatsim_event_id', 22063)->where('status', 'waiting')->count());
    }

    public function test_the_live_map_counts_a_passenger_under_the_trip_their_first_flight_started(): void
    {
        $event = $this->event();
        $p = $this->eventPassenger($event, 'YMML');
        // Landed at YSCB on the way (a diversion), then on to YMML: two legs, the first from YSSY
        PassengerFlightHistory::create(['passenger_id' => $p->id, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YSCB', 'departed_at' => now(), 'landed_at' => now()]);
        PassengerFlightHistory::create(['passenger_id' => $p->id, 'callsign' => 'QFA2', 'dep' => 'YSCB', 'arr' => 'YMML', 'departed_at' => now(), 'landed_at' => now()]);
        $p->update(['status' => 'completed', 'current_icao' => 'YMML']);

        $trip = collect($this->getJson('/flights/live/events')->assertOk()->json('events.0.trips'))->firstWhere('arr', 'YMML');

        $this->assertSame(1, $trip['completed']);
    }

    public function test_during_the_event_a_share_of_those_who_left_are_made_again(): void
    {
        config(['passengers.events.replenish' => 0.5]);
        $this->fakeFeed([$this->milkRun()]);
        Carbon::setTestNow('2026-12-21 06:15:00');
        $this->runJob();
        $trip = fn () => Passenger::where('vatsim_event_id', 22063)->where('origin_icao', 'YSSY')->where('destination_icao', 'YMML');
        $this->assertSame(40, $trip()->count());

        // 10 boarded, 10 flown (landed at YMML)
        $ids = $trip()->orderBy('id')->limit(20)->pluck('id');
        Passenger::whereIn('id', $ids->take(10))->update(['status' => 'boarded']);
        foreach ($ids->slice(10) as $id) {
            Passenger::where('id', $id)->update(['status' => 'completed', 'current_icao' => 'YMML', 'origin_icao' => 'YMML']);
            PassengerFlightHistory::create(['passenger_id' => $id, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YMML', 'departed_at' => now(), 'landed_at' => now()]);
        }

        Carbon::setTestNow('2026-12-21 07:30:00');
        $this->runJob();
        $this->assertSame(30, $trip()->where('status', 'waiting')->count(), '40 made, 20 left, 10 made again');
        $this->assertSame(50, VatsimEvent::find(22063)->generated['YSSY|YMML'], 'half of the 20 who left made again');

        Carbon::setTestNow('2026-12-21 07:45:00');
        $this->runJob();
        $this->assertSame(50, VatsimEvent::find(22063)->generated['YSSY|YMML'], 'not again for the same ones');

        Carbon::setTestNow('2026-12-21 11:15:00');
        Passenger::whereIn('id', $trip()->where('status', 'waiting')->limit(10)->pluck('id'))->update(['status' => 'boarded']);
        $this->runJob();
        $this->assertSame(50, VatsimEvent::find(22063)->generated['YSSY|YMML'], 'none after the event ends');
    }

    public function test_trips_are_kept_when_the_database_hands_back_the_routes_with_their_keys_reordered(): void
    {
        Carbon::setTestNow('2026-12-21 06:15:00');
        $this->fakeFeed([$this->milkRun()]);
        $this->runJob();

        // MySQL's JSON columns sort each object's keys (shortest first), and a trip's details were already worked out
        DB::table('vatsim_events')->where('id', 22063)->update([
            'routes' => json_encode(array_map(fn ($r) => ['route' => $r['route'], 'arrival' => $r['arrival'], 'departure' => $r['departure']], $this->milkRun()['routes'])),
            'trips' => json_encode(array_map(fn ($t) => ['route' => 'KEPT'] + $t, VatsimEvent::find(22063)->trips)),
        ]);

        Carbon::setTestNow('2026-12-21 06:30:00');
        $this->runJob();

        $this->assertSame(['KEPT'], array_values(array_unique(array_column(VatsimEvent::find(22063)->trips, 'route'))), 'the same trips, not worked out again');
    }

    public function test_events_generate_runs_the_job_now_and_says_what_it_did(): void
    {
        Carbon::setTestNow('2026-12-21 06:15:00');
        $this->fakeFeed([$this->milkRun()]);

        $this->artisan('events:generate')
            ->expectsOutputToContain('1 event(s) in the feed for PAC.')
            ->expectsOutputToContain('Milk Run Monday: made')
            ->assertSuccessful();

        $this->assertGreaterThan(0, Passenger::where('vatsim_event_id', 22063)->count());
    }

    // --- helpers ---

    /** @return array<int, array{dep: string, arr: string, route: ?string, target: int}> */
    private function trips(array $icaos, array $routes = []): array
    {
        app(TrafficGraphService::class)->refresh();

        return app(EventTrips::class)->for($icaos, $routes, Carbon::parse('2026-12-21 07:00'), Carbon::parse('2026-12-21 10:00'));
    }

    private function pairs(array $trips): array
    {
        return array_map(fn ($t) => $t['dep'].'>'.$t['arr'], $trips);
    }

    private function milkRun(): array
    {
        return [
            'id' => 22063, 'type' => 'Event', 'name' => 'Milk Run Monday', 'link' => 'https://my.vatsim.net/events/milk-run-monday-107',
            'organisers' => [['region' => 'APAC', 'division' => 'PAC', 'subdivision' => null, 'organised_by_vatsim' => false]],
            'airports' => [['icao' => 'YSSY'], ['icao' => 'YMML'], ['icao' => 'YSCB']],
            'routes' => [
                ['departure' => 'YMML', 'arrival' => 'YSSY', 'route' => 'DCT ML H129 DOSEL Y59 RIVET DCT'],
                ['departure' => 'YMML', 'arrival' => 'YSCB', 'route' => 'DCT ML H129 DOSEL Y59 ARRAN J42 CB DCT'],
                ['departure' => 'YSSY', 'arrival' => 'YMML', 'route' => 'DCT TESAT H65 LEECE Q29 ML DCT'],
                ['departure' => 'YSSY', 'arrival' => 'YSCB', 'route' => 'DCT TESAT H65 CB DCT'],
                ['departure' => 'YSCB', 'arrival' => 'YMML', 'route' => 'DCT CB UQ215 TANTA Q29 ML DCT'],
                ['departure' => 'YSCB', 'arrival' => 'YSSY', 'route' => 'DCT CB W423 CULIN Y59 TESAT DCT'],
            ],
            'start_time' => '2026-12-21T07:00:00.000000Z', 'end_time' => '2026-12-21T11:00:00.000000Z',
        ];
    }

    private function fakeFeed(array $events): void
    {
        Http::fake([GenerateEventPassengers::FEED_URL.'*' => Http::response(['data' => $events])]);
    }

    private function runJob(): void
    {
        dispatch_sync(new GenerateEventPassengers);
    }

    private function event(): VatsimEvent
    {
        return VatsimEvent::create([
            'id' => 22063, 'name' => 'Milk Run Monday', 'start_at' => '2026-12-21 07:00:00', 'end_at' => '2026-12-21 11:00:00',
            'airports' => [['icao' => 'YSSY'], ['icao' => 'YMML']], 'routes' => [],
            'trips' => [['dep' => 'YSSY', 'arr' => 'YMML', 'route' => null, 'target' => 40], ['dep' => 'YSSY', 'arr' => 'YMHB', 'route' => null, 'target' => 40]],
            'generated' => [],
        ]);
    }

    private function eventPassenger(VatsimEvent $event, string $destination, ?Carbon $since = null): Passenger
    {
        $since ??= Carbon::parse('2026-12-21 01:23:00');

        return Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => $destination, 'current_icao' => 'YSSY', 'status' => 'waiting',
            'vatsim_event_id' => $event->id, 'boardable_from' => $event->boardableFrom(), 'expires_at' => $event->cancelsAt(),
            'generated_at' => $since, 'last_movement_at' => $since,
        ]);
    }

    private function regularPassenger(string $destination, Carbon $since): Passenger
    {
        return Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => $destination, 'current_icao' => 'YSSY', 'status' => 'waiting',
            'generated_at' => $since, 'last_movement_at' => $since, 'expires_at' => $since->copy()->addDays(7),
        ]);
    }

    private function flights(string $a, string $b, int $count): void
    {
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $seq = ++$this->flightSeq;
            $at = now()->subDays(1 + $seq % 40)->subMinutes($seq);
            $rows[] = ['cid' => 1000000 + $seq, 'callsign' => "TST{$seq}", 'dep' => $a, 'arr' => $b, 'logon_time' => $at, 'departed_at' => $at, 'landed_at' => $at->copy()->addHour(), 'created_at' => now(), 'updated_at' => now()];
        }

        DB::table('flights')->insert($rows);
    }

    private function lockBoarding(string $arr): FlightSession
    {
        app(TrafficGraphService::class)->refresh();

        $session = FlightSession::create([
            'cid' => 1234567, 'callsign' => 'QFA'.random_int(100, 999), 'logon_time' => now(), 'dep' => 'YSSY', 'arr' => $arr,
            'aircraft_icao' => 'B738', 'lat' => -33.946, 'lon' => 151.177, 'altitude' => 20, 'groundspeed' => 0, 'heading' => 0,
            'relevant' => true, 'status' => 'on_ground', 'connected_on_ground' => true, 'last_seen_at' => now(),
        ]);

        $this->assertTrue(app(PassengerBoardingEngine::class)->maybeLockBoarding(
            $session, (object) ['deptime' => '0000'], 10, 'YSSY', $arr, new InternationalDestinationRouter, [], now()
        ));

        return $session;
    }
}
