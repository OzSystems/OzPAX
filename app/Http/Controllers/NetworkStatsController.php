<?php

namespace App\Http\Controllers;

use App\Services\NetworkStats;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * /stats: this week, last week and this month across the network, with the top pilots (NetworkStats).
 */
class NetworkStatsController extends Controller
{
    public function index(Request $request, NetworkStats $stats): View
    {
        $periods = NetworkStats::periods();
        $chosen = array_key_exists((string) $request->query('period'), $periods) ? (string) $request->query('period') : 'week';

        foreach ($periods as &$period) {
            $period += $stats->for($period['from'], $period['to']);
        }

        return view('network-stats', ['periods' => $periods, 'chosen' => $chosen]);
    }
}
