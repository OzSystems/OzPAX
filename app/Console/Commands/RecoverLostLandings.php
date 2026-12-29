<?php

namespace App\Console\Commands;

use App\Jobs\RecordVatsimFlights;
use App\Models\ActivityLog;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Services\InternationalDestinationRouter;
use App\Services\PassengerBoardingEngine;
use App\Support\GreatCircle;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Landings lost while V0.2.4 ran without its migration: saving landed_at failed, so the flight was never recorded and
 * its passengers went back to where they boarded. The log has when and where each one landed; its boarding decision has
 * the pilot, route, aircraft and who boarded, but is only kept for config('passengers.decision_log_days').
 *
 * The takeoff wasn't kept, so departed_at is when boarding closed. Passengers who have boarded something else since,
 * or whose trip has ended, are left as they are.
 */
class RecoverLostLandings extends Command
{
    protected $signature = 'flights:recover-landings
        {log?* : Log files to read; every laravel*.log in storage/logs if left out}
        {--apply : Restore them. Without this they are only listed}';

    protected $description = 'Restore flights whose landing could not be saved because flight_sessions had no landed_at';

    // The longest a flight could have been going since its boarding closed
    private const MAX_FLIGHT_HOURS = 24;

    public function handle(PassengerBoardingEngine $boardingEngine): int
    {
        $files = $this->argument('log') ?: (glob(storage_path('logs/laravel*.log')) ?: []);
        foreach ($files as $file) {
            if (! is_readable($file)) {
                $this->error("Can't read {$file}");

                return self::FAILURE;
            }
        }

        $landings = $this->landingsIn($files);
        $apply = (bool) $this->option('apply');
        $airports = Airport::all(['icao', 'lat', 'lon'])->keyBy('icao')
            ->map(fn (Airport $a) => ['lat' => (float) $a->lat, 'lon' => (float) $a->lon])->all();
        $router = new InternationalDestinationRouter;
        $used = [];
        $flights = $passengers = 0;

        foreach ($landings as $landing) {
            $label = "{$landing['landed_at']->format('Y-m-d H:i')} {$landing['callsign']} at {$landing['icao']}";
            $decision = $this->decisionFor($landing);
            $arr = $router->reroute($landing['icao'], $airports);

            $problem = match (true) {
                $decision === null => 'no boarding record',
                isset($used[$decision->id]) => 'already listed above',
                $this->isRecorded($decision, $landing['landed_at']) => 'already recorded',
                $this->isStillTracked($decision, $landing['landed_at']) => 'still being tracked, so it will be recorded by itself',
                $decision->dep === $arr => "landed back at {$arr}",
                $this->isImplausible($decision, $arr, $landing['landed_at'], $airports) => "could not have flown {$decision->dep}-{$arr} in that time",
                default => null,
            };

            if ($problem !== null) {
                $this->warn("Skipped {$label}: {$problem}");

                continue;
            }

            $used[$decision->id] = true;
            $ids = $this->passengersToMove($decision);
            $flights++;
            $passengers += $ids->count();

            if ($apply) {
                DB::transaction(fn () => $this->restore($landing, $decision, $arr, $ids, $boardingEngine));
            }

            $this->line(($apply ? 'Restored ' : 'Would restore ')."{$label}: CID {$decision->cid}, {$decision->dep}-{$arr} {$decision->aircraft_icao}, {$ids->count()} of {$decision->boarded} passengers");
        }

        $summary = "{$flights} of ".count($landings)." lost landings, with {$passengers} passengers.";
        if ($apply && $flights > 0) {
            ActivityLog::record('RecoverLostLandings', "Restored {$summary}");
        }
        $this->info(($apply ? 'Restored ' : 'Would restore ').$summary.($apply || $flights === 0 ? '' : ' Run again with --apply to restore them.'));

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $files
     * @return array<int, array{callsign: string, session_id: int, landed_at: Carbon, icao: string}> Oldest first
     */
    private function landingsIn(array $files): array
    {
        $landings = [];

        foreach ($files as $file) {
            // A line at a time, as a log can be bigger than PHP's memory
            $handle = fopen($file, 'r');
            while (($line = fgets($handle)) !== false) {
                if (preg_match('/could not record (\S+): .*?Unknown column \'landed_at\'.*?`landed_at` = (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d), `landed_icao` = (\w+),.*?where `id` = (\d+)\)/', $line, $m)) {
                    // Keyed, as the same line may be in two files
                    $landings["{$m[4]}|{$m[2]}"] = ['callsign' => $m[1], 'session_id' => (int) $m[4], 'landed_at' => Carbon::parse($m[2], 'UTC'), 'icao' => $m[3]];
                }
            }
            fclose($handle);
        }

        return collect($landings)->sortBy(fn (array $landing) => $landing['landed_at']->getTimestamp())->values()->all();
    }

    /** When the flight's boarding closed. A pilot who reconnected after landing took the decision to a new session, so by callsign too. */
    private function decisionFor(array $landing): ?BoardingDecision
    {
        $decisions = fn () => BoardingDecision::where('callsign', $landing['callsign'])
            ->whereBetween('decided_at', [$landing['landed_at']->copy()->subHours(self::MAX_FLIGHT_HOURS), $landing['landed_at']])
            ->select(['id', 'flight_session_id', 'cid', 'callsign', 'dep', 'arr', 'aircraft_icao', 'boarded', 'decided_at'])
            ->latest('decided_at');

        return $decisions()->where('flight_session_id', $landing['session_id'])->first() ?? $decisions()->first();
    }

    /** Whether a flight that left after this boarding, and before this landing, is there already. */
    private function isRecorded(BoardingDecision $decision, Carbon $landedAt): bool
    {
        return Flight::where('cid', $decision->cid)->where('callsign', $decision->callsign)
            ->where('landed_at', '>=', $decision->decided_at)->where('departed_at', '<=', $landedAt)->exists();
    }

    /** Whether RecordVatsimFlights still has it in the air: once the columns exist, its next poll records the landing. */
    private function isStillTracked(BoardingDecision $decision, Carbon $landedAt): bool
    {
        return FlightSession::where('cid', $decision->cid)->where('callsign', $decision->callsign)
            ->where('status', 'airborne')->where('departed_at', '<=', $landedAt)->exists();
    }

    /** @param  array<string, array{lat: float, lon: float}>  $airports */
    private function isImplausible(BoardingDecision $decision, string $arr, Carbon $landedAt, array $airports): bool
    {
        $from = $airports[$decision->dep] ?? null;
        $to = $airports[$arr] ?? null;

        if ($from === null || $to === null || $from === ['lat' => 0.0, 'lon' => 0.0] || $to === ['lat' => 0.0, 'lon' => 0.0]) {
            return false;
        }

        $hours = max(15, $decision->decided_at->diffInSeconds($landedAt, true)) / 3600;

        return GreatCircle::distanceNm($from['lat'], $from['lon'], $to['lat'], $to['lon']) / $hours > RecordVatsimFlights::MAX_AVERAGE_GROUNDSPEED_KT;
    }

    /** @return Collection<int, int> Those who boarded it, are waiting again, and haven't boarded or flown anything since */
    private function passengersToMove(BoardingDecision $decision): Collection
    {
        $boarded = PassengerEvent::where('boarding_decision_id', $decision->id)->where('type', PassengerEvent::BOARDED)->get(['id', 'passenger_id']);

        return $boarded->chunk(500)->flatMap(function (Collection $events) use ($decision) {
            $ids = $events->pluck('passenger_id');
            $boardedSince = PassengerEvent::whereIn('passenger_id', $ids)->where('type', PassengerEvent::BOARDED)
                ->where('id', '>', $events->min('id'))->where('boarding_decision_id', '!=', $decision->id)->pluck('passenger_id');
            $flownSince = PassengerFlightHistory::whereIn('passenger_id', $ids)->where('landed_at', '>=', $decision->decided_at)->pluck('passenger_id');

            return Passenger::whereIn('id', $ids->diff($boardedSince)->diff($flownSince))->where('status', 'waiting')->pluck('id');
        })->values();
    }

    /** @param  Collection<int, int>  $ids */
    private function restore(array $landing, BoardingDecision $decision, string $arr, Collection $ids, PassengerBoardingEngine $boardingEngine): void
    {
        $flight = Flight::create([
            'cid' => $decision->cid,
            'callsign' => $decision->callsign,
            'dep' => $decision->dep,
            'arr' => $arr,
            'original_dep' => $decision->dep,
            // As filed: the decision has where it was going if it diverted
            'original_arr' => $arr === $decision->arr ? $landing['icao'] : $decision->arr,
            'aircraft_icao' => $decision->aircraft_icao,
            'logon_time' => $decision->decided_at,
            'departed_at' => $decision->decided_at,
            'connected_on_ground' => true,
            'landed_at' => $landing['landed_at'],
        ]);

        // Back on board the session they flew on, so they get off as at any landing
        foreach ($ids->chunk(500) as $chunk) {
            Passenger::whereIn('id', $chunk)->update(['status' => 'boarded', 'boarded_flight_session_id' => $landing['session_id']]);
        }

        $boardingEngine->handleLegCompleted((new FlightSession)->forceFill([
            'id' => $landing['session_id'], 'callsign' => $decision->callsign, 'aircraft_icao' => $decision->aircraft_icao,
        ]), $flight);
    }
}
