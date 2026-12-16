<?php

use App\Jobs\CalculateAirportTiers;
use App\Jobs\ExpireStrandedPassengers;
use App\Jobs\GeneratePassengerItineraries;
use App\Jobs\PurgeUnflownPassengers;
use App\Jobs\RecordVatsimFlights;
use App\Jobs\SyncAirports;
use App\Jobs\TopUpPassengerNamePool;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\PassengerEvent;
use App\Models\Flight;
use App\Services\OzSystems\OzSystemsClient;
use App\Support\GreatCircle;
use Illuminate\Support\Facades\Artisan;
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

// Passengers who never flew, weeks after they were stranded
Schedule::job(new PurgeUnflownPassengers)->dailyAt('03:20');

// The passenger decision console's records, kept config('passengers.decision_log_days') days
Schedule::command('model:prune', ['--model' => [BoardingDecision::class, PassengerEvent::class]])->dailyAt('03:30');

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
