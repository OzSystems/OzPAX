<?php

use App\Jobs\CalculateAirportTiers;
use App\Jobs\ExpireStrandedPassengers;
use App\Jobs\GenerateEventPassengers;
use App\Jobs\GeneratePassengerItineraries;
use App\Jobs\PurgeUnflownPassengers;
use App\Jobs\RecordVatsimFlights;
use App\Jobs\SyncAirports;
use App\Jobs\TopUpPassengerNamePool;
use App\Models\ActivityLog;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\Flight;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Services\HomeStats;
use App\Services\OzSystems\OzSystemsClient;
use App\Support\GreatCircle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// VATSIM Flight Data
Schedule::job(new RecordVatsimFlights)->everyFifteenSeconds();

// Airport Info
Schedule::job(new SyncAirports)->daily();

// Passenger Itinirary
Schedule::job(new TopUpPassengerNamePool)->hourlyAt('18');
Schedule::job(new CalculateAirportTiers)->hourlyAt('19');
Schedule::job(new ExpireStrandedPassengers)->hourlyAt('20');
Schedule::job(new GeneratePassengerItineraries)->hourlyAt('21');

// VATSIM events: reads my.vatsim.net, cancels event passengers whose window closed, tops up upcoming events
Schedule::job(new GenerateEventPassengers)->hourlyAt('23');

// Passengers who never flew, weeks after they were stranded
Schedule::job(new PurgeUnflownPassengers)->dailyAt('21:00');

// The passenger decision console's records, kept config('passengers.decision_log_days') days
Schedule::command('model:prune', ['--model' => [BoardingDecision::class, PassengerEvent::class, ActivityLog::class]])->dailyAt('03:30');

// The copy of OzSystems' accounts (App\Services\OzSystems\Members), as on OzServer. Where nothing runs
// the scheduler, EnsureOzSystemsSession refreshes it after a page instead, once it is five minutes old.
Schedule::command('ozsystems:sync')->everyFiveMinutes()->when(fn () => OzSystemsClient::connected());

// Flights recorded before RecordVatsimFlights checked where a takeoff happened: a pilot who landed and
// took off again without refiling (circuits, pattern work) was recorded flying their old plan's
// dep -> arr in a few minutes, again and again. Each averaged faster than any aircraft can, which is
// how they are found. Flights that carried passengers are only listed, never removed.
Artisan::command('flights:remove-implausible {--dry-run : List them without removing anything}', function () {
    $airports = Airport::all(['icao', 'lat', 'lon'])->keyBy('icao');
    $found = $kept = 0;
    $remove = [];

    Flight::whereNotNull('departed_at')->whereNotNull('landed_at')->withCount('passengerLegs')
        ->orderBy('id')->chunk(1000, function ($flights) use ($airports, &$found, &$kept, &$remove) {
            foreach ($flights as $flight) {
                $a = $airports[$flight->dep] ?? null;
                $b = $airports[$flight->arr] ?? null;
                if (! $a || ! $b || ((float) $a->lat === 0.0 && (float) $a->lon === 0.0) || ((float) $b->lat === 0.0 && (float) $b->lon === 0.0)) {
                    continue;
                }
                $hours = max(15, $flight->departed_at->diffInSeconds($flight->landed_at, true)) / 3600;
                $speed = GreatCircle::distanceNm((float) $a->lat, (float) $a->lon, (float) $b->lat, (float) $b->lon) / $hours;
                if ($speed <= RecordVatsimFlights::MAX_AVERAGE_GROUNDSPEED_KT) {
                    continue;
                }
                $found++;
                $minutes = round($hours * 60, 1);
                $this->line(sprintf('%s #%d CID %d %s %s->%s %s min, %d kt%s', $flight->landed_at->format('Y-m-d H:i'), $flight->id, $flight->cid,
                    $flight->callsign, $flight->dep, $flight->arr, $minutes, $speed, $flight->passenger_legs_count ? " - kept: {$flight->passenger_legs_count} passengers" : ''));
                $flight->passenger_legs_count ? $kept++ : $remove[] = $flight->id;
            }
        });

    if (! $this->option('dry-run') && $remove !== []) {
        foreach (array_chunk($remove, 500) as $ids) {
            Flight::whereIn('id', $ids)->delete();
        }
    }

    $this->info(($this->option('dry-run') ? 'Would remove ' : 'Removed ').count($remove)." of {$found} implausible flights; {$kept} kept for carrying passengers.");
})->purpose('Remove flights that averaged faster than any aircraft can (recorded before takeoffs were checked)');

// A hard reset of passenger data after a change to the core rules: every passenger generated before the date, with
// their flights, events and names on the console, and every boarding decision from before it. Flights are kept.
Artisan::command('passengers:reset {before : Delete passengers generated before this date (UTC), e.g. 2026-12-14} {--force : Skip the confirmation}', function () {
    try {
        $before = Carbon::parse($this->argument('before'), 'UTC')->startOfDay();
    } catch (Throwable) {
        $this->error('Not a date: '.$this->argument('before'));

        return 1;
    }

    $passengers = Passenger::where('generated_at', '<', $before);
    $counts = [
        'passengers' => (clone $passengers)->count(),
        'of them on board now' => (clone $passengers)->where('status', 'boarded')->count(),
        'flights flown by them' => PassengerFlightHistory::whereIn('passenger_id', (clone $passengers)->select('id'))->count(),
        'passenger events' => PassengerEvent::whereIn('passenger_id', (clone $passengers)->select('id'))->count(),
        'boarding decisions' => BoardingDecision::where('decided_at', '<', $before)->count(),
    ];

    $this->info("Before {$before->toDateTimeString()} UTC:");
    $this->table(['', 'Rows'], collect($counts)->map(fn ($n, $what) => [$what, number_format($n)])->values()->all());

    if (array_sum($counts) === 0) {
        $this->info('Nothing to delete.');

        return 0;
    }

    if (! $this->option('force') && ! $this->confirm('Delete all of this? It cannot be undone.')) {
        $this->line('Nothing deleted.');

        return 0;
    }

    $deleted = 0;

    Passenger::where('generated_at', '<', $before)->select('id')->chunkById(1000, function ($chunk) use (&$deleted) {
        $ids = $chunk->pluck('id')->all();

        DB::transaction(function () use ($ids, &$deleted) {
            PassengerFlightHistory::whereIn('passenger_id', $ids)->delete();
            PassengerEvent::whereIn('passenger_id', $ids)->delete();
            $deleted += Passenger::whereIn('id', $ids)->delete();
        });
    });

    $decisions = 0;

    do {
        $removed = BoardingDecision::where('decided_at', '<', $before)->limit(1000)->delete();
        $decisions += $removed;
    } while ($removed > 0);

    Cache::forget(HomeStats::CACHE_KEY);

    $this->info('Deleted '.number_format($deleted).' passengers and '.number_format($decisions).' boarding decisions.');
    ActivityLog::record('PassengersReset', 'Deleted '.number_format($deleted).' passengers generated before '.$before->toDateString().' and '.number_format($decisions).' boarding decisions.', ['before' => $before->toDateString(), 'passengers' => $deleted, 'decisions' => $decisions], 'warning');

    return 0;
})->purpose('Delete every passenger generated before a date, with their flights and events, and older boarding decisions');
