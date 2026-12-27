<?php

namespace App\Http\Controllers;

use App\Models\Airport;
use App\Models\Passenger;
use App\Services\PilotStats;
use Illuminate\Http\Request;
use Illuminate\View\View;

// /dashboard: the signed-in pilot's own corner - their flight now, their figures, and the way into My stats and
// Plan a flight. Read for their CID only, as /dashboard/stats is.
class DashboardController extends Controller
{
    /** The dashboard's pages, as its tabs and the account menu list them: route name => label. */
    public const PAGES = [
        'dashboard' => 'Dashboard',
        'my-stats' => 'My stats',
        'plan-flight' => 'Plan a flight',
    ];

    public function index(Request $request): View
    {
        $user = $request->user();
        $stats = (new PilotStats((int) $user->id))->build();

        return view('dashboard', [
            'user' => $user,
            'summary' => $stats['summary'],
            'rank' => $stats['rank'],
            'live' => $stats['live'],
            'recent' => $stats['flights']->take(5),
            // The flight under way may be to somewhere they haven't landed before
            'airportNames' => Airport::whereIn('icao', $stats['live']->pluck('dep')->merge($stats['live']->pluck('arr'))->filter())->pluck('name', 'icao')
                ->union($stats['airportNames']),
            'waiting' => Passenger::where('status', 'waiting')->count(),
        ]);
    }
}
