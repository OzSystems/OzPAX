<?php

use App\Http\Controllers\Api\PilotStatsController;
use App\Http\Controllers\Api\PlanFlightController;
use App\Http\Controllers\Api\RoundupController;
use Illuminate\Support\Facades\Route;

// The week's figures for the OzSystems bot's pilot roundup (discord:pilot-roundup). Bearer token only.
Route::get('/v1/roundup', RoundupController::class)->middleware('throttle:30,1')->name('api.roundup');

// The flights that would carry the most passengers waiting now, for the OzSystems bot's /flight. Bearer token only.
Route::get('/v1/plan-flight', PlanFlightController::class)->middleware('throttle:30,1')->name('api.plan-flight');

// One pilot's month and year so far, for the OzSystems bot's /stats. Bearer token only.
Route::get('/v1/pilot-stats', PilotStatsController::class)->middleware('throttle:60,1')->name('api.pilot-stats');
