<?php

namespace App\Http\Controllers;

use App\Services\PilotStats;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

// /my-stats: the signed-in pilot's own flights and the passengers OzPAX put on them. Read for the CID
// they signed in with and no other, so nobody can see anyone else's.
class StatsController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request): View
    {
        $cid = (int) $request->user()->id;
        $years = PilotStats::years($cid);
        $year = in_array((int) $request->query('year'), $years, true) ? (int) $request->query('year') : null;

        $stats = (new PilotStats($cid, $year))->build();

        $page = LengthAwarePaginator::resolveCurrentPage();
        $flights = new LengthAwarePaginator(
            $stats['flights']->forPage($page, self::PER_PAGE)->values(),
            $stats['flights']->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => array_filter(['year' => $year])],
        );

        return view('my-stats', [...$stats, 'flights' => $flights, 'user' => $request->user(), 'year' => $year, 'years' => $years]);
    }
}
