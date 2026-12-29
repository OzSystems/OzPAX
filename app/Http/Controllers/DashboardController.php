<?php

namespace App\Http\Controllers;

use App\Jobs\RecordVatsimFlights;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Services\FlightPlanner;
use App\Services\InternationalDestinationRouter;
use App\Services\PilotStats;
use App\Services\RouteMap;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

// The signed-in pilot's own corner, one page with two tabs: /dashboard (their flight now, planning the next one, and the
// last month's flights) and /dashboard/stats (all their figures). Both addresses send the whole page with their tab open, and
// public/js/dashboard.js swaps tabs in place. For a new year, log page or plan it asks the same address for just that
// part (X-Fragment). Read for the CID they signed in with and no other, so nobody can see anyone else's.
class DashboardController extends Controller
{
    /** The page's tabs, as the page and the account menu list them: route name => label. */
    public const PAGES = [
        'dashboard' => 'Dashboard',
        'my-stats' => 'My stats',
    ];

    private const PER_PAGE = 6;

    /** The dashboard's figures, map and flights cover this many days; My stats has the rest. */
    private const RECENT_DAYS = 30;

    /** Flights listed on the dashboard before the rest are folded away. */
    private const RECENT_FLIGHTS = 10;

    public function __construct(private FlightPlanner $planner, private InternationalDestinationRouter $router, private RouteMap $routeMap) {}

    public function index(Request $request): Response
    {
        $cid = (int) $request->user()->id;

        // The browser must not keep a part under the page's own address, or Back could show it alone
        $fragment = fn (string $view, array $data) => response()->view($view, $data)->header('Cache-Control', 'no-store');

        if ($request->header('X-Fragment') === 'planner') {
            return $fragment('dashboard.planner', $this->plannerData($request, $cid));
        }

        if ($request->header('X-Fragment') === 'stats') {
            return $fragment('dashboard.stats', $this->statsData($request, $cid));
        }

        $month = (new PilotStats($cid, lastDays: self::RECENT_DAYS))->build();

        // The flight under way may be to somewhere they haven't landed before
        $liveAirports = Airport::whereIn('icao', $month['live']->pluck('dep')->merge($month['live']->pluck('arr'))->filter())->get()->keyBy('icao');

        return response()->view('dashboard', [
            'user' => $request->user(),
            'tab' => $request->routeIs('my-stats') ? 'my-stats' : 'dashboard',
            'summary' => $month['summary'],
            'rank' => $month['rank'],
            'live' => $month['live'],
            'recentDays' => self::RECENT_DAYS,
            'recent' => $month['flights'],
            'recentShown' => self::RECENT_FLIGHTS,
            'map' => $this->routeMap->build($month['flights']),
            'everFlown' => PilotStats::years($cid) !== [],
            'liveAirports' => $liveAirports,
            'terminal' => $month['live']->filter->isBoarding()->mapWithKeys(fn (FlightSession $s) => [$s->id => $this->terminal($s, $liveAirports)]),
            'airportNames' => $liveAirports->map(fn (Airport $a) => $a->name)->union($month['airportNames']),
            'planner' => $this->plannerData($request, $cid),
            'stats' => $this->statsData($request, $cid),
        ])->header('Vary', 'X-Fragment');
    }

    /**
     * Passengers waiting at the departure who would take this flight, by boarding's rules, were it the only one
     * boarding there, and when they will. Not capped at its seats.
     *
     * @param  Collection<string, Airport>  $airports
     * @return array{direct: int, connecting: int, boards_at: ?Carbon}
     */
    private function terminal(FlightSession $session, Collection $airports): array
    {
        $coords = $airports->map(fn (Airport $a) => ['lat' => (float) $a->lat, 'lon' => (float) $a->lon])->all();
        $dep = $this->router->reroute($session->dep, $coords);
        $arr = $this->router->reroute($session->arr, $coords);

        $route = $dep === null || $arr === null ? null : ($this->planner->plan($dep, $arr, $session->aircraft_icao, null, 1, withinRange: false)['routes'][0] ?? null);
        $boardsAt = Cache::get(RecordVatsimFlights::BOARDING_TIMES_KEY)[$session->id] ?? null;

        return [
            'direct' => $route['direct'] ?? 0,
            'connecting' => $route['connecting'] ?? 0,
            'boards_at' => $boardsAt !== null ? Carbon::parse($boardsAt) : null,
        ];
    }

    /** My stats: all time or one year, with a page of the flight log. */
    private function statsData(Request $request, int $cid): array
    {
        $years = PilotStats::years($cid);
        $year = in_array((int) $request->query('year'), $years, true) ? (int) $request->query('year') : null;
        $stats = (new PilotStats($cid, $year))->build();

        $page = LengthAwarePaginator::resolveCurrentPage();
        $flights = new LengthAwarePaginator(
            $stats['flights']->forPage($page, self::PER_PAGE)->values(),
            $stats['flights']->count(),
            self::PER_PAGE,
            $page,
            ['path' => route('my-stats'), 'query' => array_filter(['year' => $year])],
        );

        return [
            ...$stats,
            'flights' => $flights,
            'map' => $this->routeMap->build($stats['flights']),
            'flightsSince' => PilotStats::flightsSince(),
            'passengersSince' => CarbonImmutable::parse(config('passengers.recorded_since')),
            'cid' => $cid,
            'year' => $year,
            'years' => $years,
        ];
    }

    /** The planner: the flights that would carry the most of the passengers waiting now, once asked (FlightPlanner). */
    private function plannerData(Request $request, int $cid): array
    {
        $fields = ['dep', 'arr', 'aircraft', 'max_nm'];
        $query = $request->only($fields);
        $asked = $request->hasAny($fields);
        $valid = Validator::make($query, [
            'dep' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,4}$/'],
            'arr' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{3,4}$/'],
            'aircraft' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{2,4}$/'],
            'max_nm' => ['nullable', 'integer', 'min:50', 'max:10000'],
        ])->passes();

        $text = fn (string $key) => is_string($query[$key] ?? null) ? strtoupper($query[$key]) : null;
        $input = ['dep' => $text('dep'), 'arr' => $text('arr'), 'aircraft' => $text('aircraft'), 'max_nm' => $text('max_nm')];
        $from = null;

        // Until they ask, from where the flight under way or their last one ends, in the same aircraft
        if (! $asked) {
            $from = FlightSession::where('cid', $cid)->where('relevant', true)->orderByDesc('last_seen_at')->first(['arr', 'aircraft_icao'])
                ?? Flight::where('cid', $cid)->whereNotNull('landed_at')->orderByDesc('landed_at')->first(['arr', 'aircraft_icao']);
            $input = [...$input, 'dep' => $from?->arr, 'aircraft' => $from?->aircraft_icao];
        }

        $rerouted = [];
        $plan = null;

        if ($asked && $valid) {
            // An overseas airport flies as the nearest international destination, as a real flight plan would
            $coords = Airport::whereIn('icao', array_filter([$input['dep'], $input['arr']]))->get(['icao', 'lat', 'lon'])
                ->mapWithKeys(fn (Airport $a) => [$a->icao => ['lat' => (float) $a->lat, 'lon' => (float) $a->lon]])->all();
            $dep = $this->router->reroute($input['dep'], $coords);
            $arr = $this->router->reroute($input['arr'], $coords);

            $rerouted = array_filter(['dep' => $dep !== $input['dep'] ? $dep : null, 'arr' => $arr !== $input['arr'] ? $arr : null]);
            $plan = $this->planner->plan($dep, $arr, $input['aircraft'], $input['max_nm'] !== null ? (int) $input['max_nm'] : null);
        }

        return [
            'input' => $input,
            'asked' => $asked,
            'invalid' => ! $valid,
            'flying' => $from instanceof FlightSession,
            'fromLast' => filled($from?->arr),
            'rerouted' => $rerouted,
            'plan' => $plan,
            'waiting' => Passenger::where('status', 'waiting')->count(),
            'aircraftTypes' => AircraftType::orderBy('icao_type')->get(['icao_type', 'name', 'max_pax']),
        ];
    }
}
