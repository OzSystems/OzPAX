<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\ConsoleController;
use App\Http\Controllers\ConsoleToolsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\NetworkStatsController;
use App\Http\Controllers\PlanFlightController;
use App\Http\Controllers\StatsController;
use App\Http\Middleware\CountPageVisit;
use App\Jobs\GeneratePassengerItineraries;
use App\Jobs\RecordVatsimFlights;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Services\HomeStats;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The homepage, with the figures for flights, passengers and pilots (HomeStats)
Route::get('/', fn (HomeStats $stats) => view('welcome', ['stats' => $stats->get()]))->name('welcome');

Route::get('/credits', function () {
    return view('credits');
})->name('credits');

Route::get('/flights/live', [MapController::class, 'live'])->middleware(CountPageVisit::class.':live')->name('live');
Route::get('/flights/live/flights', [MapController::class, 'liveFlights'])->name('live.flights');
Route::get('/flights/live/airports', [MapController::class, 'liveAirports'])->name('live.airports');
Route::get('/flights/live/passengers', [MapController::class, 'livePassengers'])->name('live.passengers');
Route::get('/flights/live/most-travelled', [MapController::class, 'liveMostTravelled'])->name('live.most-travelled');
Route::get('/flights/live/itinerary-stats', [MapController::class, 'liveItineraryStats'])->name('live.itinerary-stats');
Route::get('/flights/live/events', [MapController::class, 'liveEvents'])->name('live.events');
Route::get('/flights/live/flights/{session}/manifest', [MapController::class, 'flightManifest'])->name('live.flights.manifest');
Route::get('/flights/live/passengers/{passenger}', [MapController::class, 'passengerDetail'])->name('live.passengers.show');

Route::get('/flights/fir-boundaries', [MapController::class, 'firBoundaries'])->name('fir-boundaries');

Route::get('/flights/past', [MapController::class, 'pastFlights'])->middleware(CountPageVisit::class.':history')->name('past-flights');
Route::get('/flights/past/airports', [MapController::class, 'pastAirports'])->name('past-flights.airports');
Route::get('/flights/past/routes', [MapController::class, 'pastRoutes'])->name('past-flights.routes');
Route::get('/flights/recent', [MapController::class, 'recent'])->middleware(CountPageVisit::class.':recent')->name('recent');
Route::get('/flights/recent/airports', [MapController::class, 'recentAirports'])->name('recent.airports');
Route::get('/flights/recent/routes', [MapController::class, 'recentRoutes'])->name('recent.routes');

Route::get('/stats', [NetworkStatsController::class, 'index'])->middleware(['throttle:60,1,stats', CountPageVisit::class.':stats'])->name('stats');

Route::get('/flights/heatmap', [MapController::class, 'heatmap'])->middleware(CountPageVisit::class.':heatmap')->name('heatmap');

// The signed-in pilot's dashboard: their own flights and passengers, read for their CID only, and flights to plan
Route::middleware('auth')->prefix('dashboard')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->middleware(['throttle:30,1,dashboard', CountPageVisit::class.':dashboard'])->name('dashboard');
    Route::get('/stats', [StatsController::class, 'index'])->middleware(['throttle:30,1,my-stats', CountPageVisit::class.':my-stats'])->name('my-stats');
    Route::get('/plan-flight', [PlanFlightController::class, 'index'])->middleware(['throttle:20,1,plan-flight', CountPageVisit::class.':plan-flight'])->name('plan-flight');
});
Route::get('/my-stats', fn (Request $request) => redirect('/dashboard/stats'.($request->getQueryString() ? '?'.$request->getQueryString() : ''), 301));

// Everything below needs an OzPAX attribute from OzSystems (App\Support\Access), held through a role; a Lead Developer
// holds them all. Guests are sent to log in; anyone signed in without it is refused.

// OzPAX Live Map: Explore Passengers - picking a random passenger at an airport, and visualising a passenger's options
Route::middleware(['auth', 'can:'.Access::EXPLORE_PASSENGERS])->group(function () {
    Route::get('/flights/live/airports/{icao}/random-passenger', [MapController::class, 'randomPassenger'])->name('live.random-passenger');
    Route::get('/flights/live/passengers/{passenger}/options', [MapController::class, 'passengerOptions'])->name('live.passengers.options');
});

Route::middleware(['auth', 'throttle:120,1,console'])->prefix('console')->name('console.')->group(function () {
    // Any console attribute: the console home, which shows each holder the parts they hold
    Route::get('/', [ConsoleController::class, 'index'])->middleware('can:'.Access::OPEN_CONSOLE)->name('index');

    // OzPAX Console: View Passenger Decisions
    Route::middleware('can:'.Access::VIEW_DECISIONS)->group(function () {
        Route::get('/passengers/{passenger}', [ConsoleController::class, 'passenger'])->name('passenger');
        Route::get('/decisions/{decision}', [ConsoleController::class, 'decision'])->name('decision');
    });

    // OzPAX Console: View Reports
    Route::middleware('can:'.Access::VIEW_REPORTS)->group(function () {
        Route::get('/viability', [ConsoleController::class, 'viability'])->name('viability');
        Route::get('/viability/passenger', [ConsoleController::class, 'viabilityPassenger'])->name('viability.passenger');
        Route::get('/visits', [ConsoleController::class, 'visits'])->name('visits');
        Route::get('/activity', [ActivityController::class, 'index'])->name('activity');
        Route::get('/changes', [ConsoleToolsController::class, 'changes'])->name('changes');
        Route::get('/aircraft-types', [ConsoleToolsController::class, 'aircraftTypes'])->name('aircraft-types');
        Route::post('/aircraft-types/check', [ConsoleToolsController::class, 'checkAircraftTypes'])->name('aircraft-types.check');
        Route::get('/international', [ConsoleToolsController::class, 'international'])->name('international');
    });

    // OzPAX Console: Admin - the buttons on report pages that change data for everyone
    Route::middleware(['can:'.Access::ADMIN, 'throttle:10,1,admin'])->group(function () {
        Route::post('/changes/recalculate', [ConsoleToolsController::class, 'recalculateChanges'])->name('changes.recalculate');
        Route::post('/international/add', [ConsoleToolsController::class, 'addInternational'])->name('international.add');
    });
});

// OzPAX Console: Admin - the console home's admin buttons
Route::middleware(['auth', 'can:'.Access::ADMIN, 'throttle:10,1,admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::post('/itineraries/clear', [AdminController::class, 'clearItineraries'])->name('itineraries.clear');
    Route::post('/itineraries/generate', [AdminController::class, 'generateItineraries'])->name('itineraries.generate');
    Route::post('/airports/reclassify', [AdminController::class, 'reclassifyAirports'])->name('airports.reclassify');
    Route::post('/passengers/purge', [AdminController::class, 'purgePassengers'])->name('passengers.purge');
});

// These pages moved into the console
Route::redirect('/flights/past/changes', '/console/changes', 301);
Route::redirect('/flights/aircraft-types', '/console/aircraft-types', 301);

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
