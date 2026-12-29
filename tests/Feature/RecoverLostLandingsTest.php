<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Landings lost while flight_sessions had no landed_at are restored from the log and the boarding decisions. */
class RecoverLostLandingsTest extends TestCase
{
    use RefreshDatabase;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 09:00:00');
        $this->log = tempnam(sys_get_temp_dir(), 'ozpax');

        foreach (['YSSY' => [-33.946, 151.177], 'YMML' => [-37.669, 144.841], 'YBBN' => [-27.384, 153.117], 'YPPH' => [-31.940, 115.967]] as $icao => [$lat, $lon]) {
            Airport::create(['icao' => $icao, 'name' => $icao, 'lat' => $lat, 'lon' => $lon, 'is_vatpac' => true]);
        }
    }

    protected function tearDown(): void
    {
        unlink($this->log);
        parent::tearDown();
    }

    public function test_it_only_lists_them_until_told_to_apply(): void
    {
        $passenger = $this->boarded($this->decision(), 'YMML');
        $this->logLanding();

        $this->artisan('flights:recover-landings', ['log' => [$this->log]])
            ->expectsOutputToContain('Would restore 1 of 1 lost landings, with 1 passengers.')->assertSuccessful();

        $this->assertSame(0, Flight::count());
        $this->assertSame(['waiting', 'YSSY'], [$passenger->fresh()->status, $passenger->fresh()->current_icao]);
    }

    public function test_the_flight_and_its_passengers_are_restored_once(): void
    {
        $decision = $this->decision();
        $direct = $this->boarded($decision, 'YMML');
        $connecting = $this->boarded($decision, 'YPPH');
        $this->logLanding();

        $this->recover();
        $this->recover();

        $flight = Flight::sole();
        $this->assertSame([1234567, 'QFA401', 'YSSY', 'YMML', 'YMML', 'B738'], [$flight->cid, $flight->callsign, $flight->dep, $flight->arr, $flight->original_arr, $flight->aircraft_icao]);
        $this->assertSame('2026-12-29 03:00:00', $flight->departed_at->toDateTimeString());
        $this->assertSame('2026-12-29 04:34:20', $flight->landed_at->toDateTimeString());
        $this->assertSame(['completed', 'YMML', null], [$direct->fresh()->status, $direct->fresh()->current_icao, $direct->fresh()->boarded_flight_session_id]);
        $this->assertSame(['waiting', 'YMML', null], [$connecting->fresh()->status, $connecting->fresh()->current_icao, $connecting->fresh()->boarded_flight_session_id]);
        $this->assertSame(2, PassengerFlightHistory::where('flight_id', $flight->id)->count());
    }

    public function test_passengers_who_have_moved_on_are_left_alone(): void
    {
        $decision = $this->decision();
        $boardedAgain = $this->boarded($decision, 'YMML');
        $later = $this->decision(['callsign' => 'QFA403', 'flight_session_id' => 600, 'decided_at' => '2026-12-29 06:00:00']);
        PassengerEvent::record([$boardedAgain->id], PassengerEvent::BOARDED, 'YSSY', 'Boarded QFA403', $later->id);
        $boardedAgain->update(['status' => 'boarded', 'boarded_flight_session_id' => 600]);
        $returnedAgain = $this->boarded($decision, 'YMML');
        PassengerEvent::record([$returnedAgain->id], PassengerEvent::BOARDED, 'YSSY', 'Boarded QFA403', $later->id);
        $stranded = $this->boarded($decision, 'YMML');
        $stranded->update(['status' => 'stranded']);
        $this->logLanding();

        $this->recover();

        $this->assertSame(1, Flight::count());
        $this->assertSame(0, PassengerFlightHistory::count());
        $this->assertSame(['boarded', 600], [$boardedAgain->fresh()->status, (int) $boardedAgain->fresh()->boarded_flight_session_id]);
        $this->assertSame(['waiting', 'YSSY'], [$returnedAgain->fresh()->status, $returnedAgain->fresh()->current_icao]);
        $this->assertSame('stranded', $stranded->fresh()->status);
    }

    public function test_a_diversion_ends_where_it_landed(): void
    {
        $passenger = $this->boarded($this->decision(), 'YMML');
        $this->logLanding(icao: 'YBBN');

        $this->recover();

        $this->assertSame(['YBBN', 'YMML'], [Flight::sole()->arr, Flight::sole()->original_arr]);
        $this->assertSame(['waiting', 'YBBN'], [$passenger->fresh()->status, $passenger->fresh()->current_icao]);
    }

    public function test_a_pilot_who_reconnected_after_landing_is_found_by_callsign(): void
    {
        $this->decision(['flight_session_id' => 555]);
        $this->logLanding();

        $this->recover();

        $this->assertSame(1, Flight::count());
    }

    public function test_flights_with_no_record_already_recorded_or_still_tracked_are_skipped(): void
    {
        $this->logLanding('QTR1F', 501);

        // Its only boarding was for an earlier flight, which was recorded
        $this->decision(['callsign' => 'QFA1', 'flight_session_id' => 490]);
        Flight::create(['cid' => 1234567, 'callsign' => 'QFA1', 'dep' => 'YSSY', 'arr' => 'YMML', 'logon_time' => '2026-12-29 02:00:00',
            'departed_at' => '2026-12-29 03:05:00', 'landed_at' => '2026-12-29 04:10:00']);
        $this->logLanding('QFA1', 502);

        $this->decision(['callsign' => 'QFA2', 'flight_session_id' => 503]);
        FlightSession::create(['cid' => 1234567, 'callsign' => 'QFA2', 'logon_time' => '2026-12-29 02:00:00', 'dep' => 'YSSY', 'arr' => 'YMML',
            'status' => 'airborne', 'departed_at' => '2026-12-29 03:05:00', 'last_seen_at' => now()]);
        $this->logLanding('QFA2', 503);

        $this->artisan('flights:recover-landings', ['log' => [$this->log], '--apply' => true])
            ->expectsOutputToContain('QTR1F at YMML: no boarding record')
            ->expectsOutputToContain('QFA1 at YMML: already recorded')
            ->expectsOutputToContain('QFA2 at YMML: still being tracked')
            ->expectsOutputToContain('Restored 0 of 3')->assertSuccessful();

        $this->assertSame(1, Flight::count());
    }

    private function recover(): void
    {
        $this->artisan('flights:recover-landings', ['log' => [$this->log], '--apply' => true])->assertSuccessful();
    }

    private function decision(array $attributes = []): BoardingDecision
    {
        return BoardingDecision::create($attributes + [
            'flight_session_id' => 500, 'cid' => 1234567, 'callsign' => 'QFA401', 'dep' => 'YSSY', 'arr' => 'YMML', 'aircraft_icao' => 'B738',
            'seats' => 174, 'boarded' => 2, 'candidates' => [], 'groups' => [], 'decided_at' => '2026-12-29 03:00:00',
        ]);
    }

    /** Someone who boarded that flight and was put back where they boarded when its landing was lost. */
    private function boarded(BoardingDecision $decision, string $destination): Passenger
    {
        $passenger = Passenger::create([
            'origin_icao' => 'YSSY', 'destination_icao' => $destination, 'current_icao' => 'YSSY', 'status' => 'waiting',
            'generated_at' => now()->subDay(), 'last_movement_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        PassengerEvent::record([$passenger->id], PassengerEvent::BOARDED, 'YSSY', 'Boarded', $decision->id, $decision->decided_at);
        PassengerEvent::record([$passenger->id], PassengerEvent::RETURNED, null, 'Disconnected before landing');

        return $passenger;
    }

    /** The line as the live server logged it. */
    private function logLanding(string $callsign = 'QFA401', int $session = 500, string $icao = 'YMML'): void
    {
        $sql = "(Connection: mysql, Host: localhost, Port: 3306, Database: ozpax, SQL: update `flight_sessions` set `lat` = -41.53811, `status` = on_ground, `last_seen_at` = 2026-12-29 04:34:20, `landed_at` = 2026-12-29 04:34:20, `landed_icao` = {$icao}, `stationary_since` = ?, `diverted_from` = ?, `flight_sessions`.`updated_at` = 2026-12-29 04:34:20 where `id` = {$session})";
        $error = "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'landed_at' in 'SET' {$sql}";
        file_put_contents($this->log, "[2026-12-29 04:34:20] production.ERROR: RecordVatsimFlights: could not record {$callsign}: {$error} {\"exception\":\"[object] ({$error}\n[stacktrace]\n#0 {main}\n", FILE_APPEND);
    }
}
