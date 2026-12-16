<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\ConsoleController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\StatsController;
use App\Http\Middleware\CountPageVisit;
use App\Jobs\GeneratePassengerItineraries;
use App\Jobs\RecordVatsimFlights;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('welcome');

Route::get('/credits', function () {
    return view('credits');
})->name('credits');

Route::get('/flights/live', [MapController::class, 'live'])->middleware(CountPageVisit::class.':live')->name('live');
Route::get('/flights/live/flights', [MapController::class, 'liveFlights'])->name('live.flights');
Route::get('/flights/live/airports', [MapController::class, 'liveAirports'])->name('live.airports');
Route::get('/flights/live/passengers', [MapController::class, 'livePassengers'])->name('live.passengers');
Route::get('/flights/live/most-travelled', [MapController::class, 'liveMostTravelled'])->name('live.most-travelled');
Route::get('/flights/live/itinerary-stats', [MapController::class, 'liveItineraryStats'])->name('live.itinerary-stats');
Route::get('/flights/live/passengers/{passenger}', [MapController::class, 'passengerDetail'])->name('live.passengers.show');

Route::get('/flights/fir-boundaries', [MapController::class, 'firBoundaries'])->name('fir-boundaries');

Route::get('/flights/past', [MapController::class, 'pastFlights'])->middleware(CountPageVisit::class.':history')->name('past-flights');
Route::get('/flights/past/airports', [MapController::class, 'pastAirports'])->name('past-flights.airports');
Route::get('/flights/past/routes', [MapController::class, 'pastRoutes'])->name('past-flights.routes');
// Monitoring pages, and the jobs their buttons run: Developers only (the OzSystems role, see
// AppServiceProvider). Guests are sent to log in; anyone else signed in is refused.
Route::middleware(['auth', 'can:developer'])->group(function () {
    // The live map's "visualise all options" for one passenger, and picking a passenger to look at
    Route::get('/flights/live/airports/{icao}/random-passenger', [MapController::class, 'randomPassenger'])->name('live.random-passenger');
    Route::get('/flights/live/passengers/{passenger}/options', [MapController::class, 'passengerOptions'])->name('live.passengers.options');

    Route::get('/flights/past/changes', [MapController::class, 'changes'])->name('past-flights.changes');
    Route::post('/flights/past/changes/recalculate', [MapController::class, 'recalculateChanges'])->name('past-flights.changes.recalculate');

    Route::get('/flights/aircraft-types', [MapController::class, 'aircraftTypes'])->name('aircraft-types');
    Route::post('/flights/aircraft-types/check', [MapController::class, 'checkAircraftTypes'])->name('aircraft-types.check');
});

Route::get('/flights/recent', [MapController::class, 'recent'])->middleware(CountPageVisit::class.':recent')->name('recent');
Route::get('/flights/recent/airports', [MapController::class, 'recentAirports'])->name('recent.airports');
Route::get('/flights/recent/routes', [MapController::class, 'recentRoutes'])->name('recent.routes');

Route::get('/flights/heatmap', [MapController::class, 'heatmap'])->middleware(CountPageVisit::class.':heatmap')->name('heatmap');

// The signed-in pilot's own flights and passengers. Nobody else's: read for their CID only (StatsController).
Route::get('/my-stats', [StatsController::class, 'index'])->middleware(['auth', 'throttle:30,1,my-stats', CountPageVisit::class.':my-stats'])->name('my-stats');

// Admin buttons in the console: Lead Developers only (see AppServiceProvider)
Route::middleware(['auth', 'can:lead-developer', 'throttle:10,1,admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::post('/itineraries/clear', [AdminController::class, 'clearItineraries'])->name('itineraries.clear');
    Route::post('/itineraries/generate', [AdminController::class, 'generateItineraries'])->name('itineraries.generate');
    Route::post('/airports/reclassify', [AdminController::class, 'reclassifyAirports'])->name('airports.reclassify');
    Route::post('/passengers/purge', [AdminController::class, 'purgePassengers'])->name('passengers.purge');
});

// The passenger decision console: why each passenger did or didn't board each flight. Anyone holding the OzPAX
// attribute in OzSystems (AppServiceProvider::CONSOLE_ATTRIBUTE).
Route::middleware(['auth', 'can:'.AppServiceProvider::CONSOLE_ATTRIBUTE, 'throttle:120,1,console'])->prefix('console')->name('console.')->group(function () {
    Route::get('/', [ConsoleController::class, 'index'])->name('index');
    Route::get('/visits', [ConsoleController::class, 'visits'])->name('visits');
    Route::get('/viability', [ConsoleController::class, 'viability'])->name('viability');
    Route::get('/passengers/{passenger}', [ConsoleController::class, 'passenger'])->name('passenger');
    Route::get('/decisions/{decision}', [ConsoleController::class, 'decision'])->name('decision');
});

// Signing in - through OzSystems, as on OzServer
Route::prefix('auth')->group(function () {
    Route::get('/sso/login', [AuthController::class, 'login'])->middleware('guest')->name('auth.sso.login');
    Route::get('/ozsystems/callback', [AuthController::class, 'callback'])->middleware(['guest', 'throttle:30,1'])->name('auth.ozsystems.callback');
    Route::get('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('auth.logout');
});

// Local-only trigger to run the VATSIM ingest on demand without waiting for
// the schedule - not exposed outside local so it can't be hit in production.
Route::get('/dev/record-vatsim-flights', function () {
    abort_unless(app()->environment('local'), 404);

    $before = ['sessions' => FlightSession::count(), 'flights' => Flight::count()];

    RecordVatsimFlights::dispatchSync();

    $after = ['sessions' => FlightSession::count(), 'flights' => Flight::count()];

    return response()->json([
        'before' => $before,
        'after' => $after,
        'flights_recorded_this_run' => $after['flights'] - $before['flights'],
    ]);
});

// Local-only trigger to run the daily passenger generation on demand.
Route::get('/dev/generate-passenger-itineraries', function () {
    abort_unless(app()->environment('local'), 404);

    $before = Passenger::count();

    GeneratePassengerItineraries::dispatchSync();

    return response()->json([
        'passengers_before' => $before,
        'passengers_after' => Passenger::count(),
    ]);
});
