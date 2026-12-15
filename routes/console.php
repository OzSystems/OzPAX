<?php

use App\Jobs\CalculateAirportTiers;
use App\Jobs\ExpireStrandedPassengers;
use App\Jobs\GeneratePassengerItineraries;
use App\Jobs\RecordVatsimFlights;
use App\Jobs\SyncAirports;
use App\Jobs\TopUpPassengerNamePool;
use App\Services\OzSystems\OzSystemsClient;
use Illuminate\Support\Facades\Schedule;

// VATSIM Flight Data
Schedule::job(new RecordVatsimFlights)->everyFifteenSeconds();

// Airport Info
Schedule::job(new SyncAirports)->daily();

// Passenger Itinirary
Schedule::job(new TopUpPassengerNamePool)->hourlyAt('18');
Schedule::job(new CalculateAirportTiers)->hourlyAt('19');
Schedule::job(new ExpireStrandedPassengers)->hourlyAt('20');
Schedule::job(new GeneratePassengerItineraries)->hourlyAt('20');

// The copy of OzSystems' accounts (App\Services\OzSystems\Members), as on OzServer. Where nothing runs
// the scheduler, EnsureOzSystemsSession refreshes it after a page instead, once it is five minutes old.
Schedule::command('ozsystems:sync')->everyFiveMinutes()->when(fn () => OzSystemsClient::connected());
