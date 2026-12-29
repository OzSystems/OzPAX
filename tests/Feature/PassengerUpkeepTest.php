<?php

namespace Tests\Feature;

use App\Jobs\ExpireStrandedPassengers;
use App\Jobs\PurgeUnflownPassengers;
use App\Jobs\TopUpPassengerNamePool;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Models\PassengerName;
use App\Services\PassengerBoardingEngine;
use App\Services\PassengerNamePool;
use App\Services\RandomUserNameProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Old passengers who never flew are purged, names are shared and nobody is left without one, and a disconnect
 * puts passengers back at their last stop.
 */
class PassengerUpkeepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 09:00:00');
        config(['passengers.purge_unflown_after_days' => 14, 'passengers.stranding_dampening_window_days' => 14]);
    }

    public function test_only_old_passengers_who_never_flew_are_purged(): void
    {
        $old = $this->passenger('stranded', daysAgo: 15);
        $oldCancelled = $this->passenger('cancelled', daysAgo: 15);
        $recent = $this->passenger('stranded', daysAgo: 13);
        $flew = $this->passenger('stranded', daysAgo: 15);
        PassengerFlightHistory::create(['passenger_id' => $flew->id, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YMML', 'landed_at' => now()->subWeeks(10)]);
        $completed = $this->passenger('completed', daysAgo: 15);
        $waiting = $this->passenger('waiting', daysAgo: 15);
        PassengerEvent::record([$old->id], PassengerEvent::STRANDED, 'YSSY', 'stranded');

        $job = new PurgeUnflownPassengers;
        app()->call([$job, 'handle']);

        $this->assertSame(2, $job->purged);
        $this->assertNull($old->fresh());
        $this->assertNull($oldCancelled->fresh());
        $this->assertNotNull($recent->fresh());
        $this->assertNotNull($flew->fresh());
        $this->assertNotNull($completed->fresh());
        $this->assertNotNull($waiting->fresh());
        $this->assertSame(0, PassengerEvent::where('passenger_id', $old->id)->count());
    }

    public function test_the_purge_never_comes_sooner_than_the_stranding_window(): void
    {
        config(['passengers.purge_unflown_after_days' => 3, 'passengers.stranding_dampening_window_days' => 14]);
        $insideWindow = $this->passenger('stranded', daysAgo: 10);

        app()->call([new PurgeUnflownPassengers, 'handle']);

        $this->assertNotNull($insideWindow->fresh());
    }

    public function test_everyone_out_of_time_is_stranded_however_many_are_waiting(): void
    {
        // More than one batch. Nothing is flown here, so staying put is the only way to still be waiting
        $row = ['origin_icao' => 'YSSY', 'current_icao' => 'YSSY', 'destination_icao' => 'YSSY', 'status' => 'waiting', 'generated_at' => now(), 'last_movement_at' => now()];
        foreach (array_chunk(range(1, 2500), 100) as $batch) {
            Passenger::insert(array_map(fn (int $i) => $row + ['expires_at' => $i % 2 === 0 ? now()->subMinute() : now()->addDay()], $batch));
        }

        app()->call([new ExpireStrandedPassengers, 'handle']);

        $this->assertSame(1250, Passenger::where('status', 'stranded')->count());
        $this->assertSame(1250, Passenger::where('status', 'waiting')->where('expires_at', '>', now())->count());
        $this->assertSame(1250, PassengerEvent::where('type', PassengerEvent::STRANDED)->count());
    }

    public function test_names_are_shared_so_nobody_goes_without(): void
    {
        PassengerName::create(['full_name' => 'Julio Soto', 'source' => 'test']);
        PassengerName::create(['full_name' => 'Ana Lima', 'source' => 'test']);

        $names = app(PassengerNamePool::class)->pick(10);

        $this->assertCount(10, $names);
        $this->assertEqualsCanonicalizing(['Ana Lima', 'Julio Soto'], $names->pluck('full_name')->unique()->values()->all());
    }

    public function test_the_top_up_fills_the_pool_and_names_the_nameless(): void
    {
        config(['passengers.name_pool.target' => 30, 'passengers.name_pool.batch_size' => 20]);

        $this->app->instance(RandomUserNameProvider::class, new class extends RandomUserNameProvider
        {
            public function fetchNames(int $count): array
            {
                return array_map(fn ($i) => ['full_name' => "Name {$i}", 'gender' => null, 'nationality' => null], range(1, $count));
            }
        });

        $nameless = $this->passenger('waiting', daysAgo: 0);
        $ended = $this->passenger('stranded', daysAgo: 0);

        app()->call([new TopUpPassengerNamePool, 'handle']);

        $this->assertSame(30, PassengerName::count());
        $this->assertNotNull($nameless->fresh()->name_id);
        $this->assertNull($ended->fresh()->name_id, 'a finished trip is left as it was');
    }

    public function test_a_disconnect_puts_passengers_back_at_their_last_stop(): void
    {
        $passenger = Passenger::create([
            'origin_icao' => 'YPPH', 'destination_icao' => 'YBAS', 'current_icao' => 'YPPH', 'status' => 'waiting',
            'generated_at' => now(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        $engine = app(PassengerBoardingEngine::class);

        // Lands at YBRM on the way
        $first = $this->flightSession('QFA1', 'YPPH', 'YBRM');
        $passenger->update(['status' => 'boarded', 'boarded_flight_session_id' => $first->id]);
        $engine->handleLegCompleted($first, $this->flight($first));

        $passenger->refresh();
        // origin_icao rolls forward with each landing
        $this->assertSame(['YBRM', 'YBRM', 'waiting'], [$passenger->origin_icao, $passenger->current_icao, $passenger->status]);

        // Boards on, then that flight disconnects
        $second = $this->flightSession('QFA2', 'YBRM', 'YBAS');
        $passenger->update(['status' => 'boarded', 'boarded_flight_session_id' => $second->id]);
        $engine->handleDisconnect($second);

        $passenger->refresh();
        $this->assertSame(['YBRM', 'YBRM', 'waiting'], [$passenger->origin_icao, $passenger->current_icao, $passenger->status]);
    }

    private function passenger(string $status, int $daysAgo): Passenger
    {
        $at = now()->subDays($daysAgo);
        $passenger = Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => 'YMML', 'current_icao' => 'YSSY', 'status' => $status,
            'generated_at' => $at, 'last_movement_at' => $at, 'expires_at' => $at->copy()->addDays(7),
        ]);
        Passenger::where('id', $passenger->id)->update(['updated_at' => $at]);

        return $passenger;
    }

    private function flightSession(string $callsign, string $dep, string $arr): FlightSession
    {
        return FlightSession::create([
            'cid' => 1234567, 'callsign' => $callsign, 'logon_time' => now(), 'dep' => $dep, 'arr' => $arr,
            'status' => 'airborne', 'connected_on_ground' => true, 'departed_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    private function flight(FlightSession $session): Flight
    {
        return Flight::create([
            'cid' => $session->cid, 'callsign' => $session->callsign, 'dep' => $session->dep, 'arr' => $session->arr,
            'logon_time' => now(), 'departed_at' => now(), 'landed_at' => now()->addHour(),
        ]);
    }
}
