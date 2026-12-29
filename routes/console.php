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
use App\Models\BoardingDecision;
use App\Models\PassengerEvent;
use App\Services\OzSystems\OzSystemsClient;
use Illuminate\Support\Facades\Schedule;

// The schedule only. Commands live in app/Console/Commands (flights:remove-implausible, flights:recover-landings, passengers:reset, ozsystems:sync).

// VATSIM Flight Data
Schedule::job(new RecordVatsimFlights)->everyFifteenSeconds();

// Airport Info
Schedule::job(new SyncAirports)->daily();

// Passenger Itinirary
Schedule::job(new TopUpPassengerNamePool)->hourlyAt('18');
Schedule::job(new CalculateAirportTiers)->hourlyAt('19');
Schedule::job(new ExpireStrandedPassengers)->hourlyAt('20');
Schedule::job(new GeneratePassengerItineraries)->hourlyAt('21');

// VATSIM events: reads my.vatsim.net, cancels event passengers whose window closed, builds up and tops up events
Schedule::job(new GenerateEventPassengers)->everyFifteenMinutes();

// Passengers who never flew, weeks after they were stranded
Schedule::job(new PurgeUnflownPassengers)->dailyAt('21:00');

// The passenger decision console's records, kept config('passengers.decision_log_days') days
Schedule::command('model:prune', ['--model' => [BoardingDecision::class, PassengerEvent::class, ActivityLog::class]])->dailyAt('03:30');

// The copy of OzSystems' accounts (App\Services\OzSystems\Members), as on OzServer. Where nothing runs
// the scheduler, EnsureOzSystemsSession refreshes it after a page instead, once it is five minutes old.
// At :02, :07, ...: each site syncs in its own minute (OzBays 1, OzPAX 2, OzServer 4), so OzSystems never gets all three at once
Schedule::command('ozsystems:sync')->cron('2-59/5 * * * *')->withoutOverlapping()->when(fn () => OzSystemsClient::connected());
