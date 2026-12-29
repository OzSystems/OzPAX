<?php

namespace App\Http\Controllers;

use App\Jobs\CalculateAirportTiers;
use App\Jobs\RecordVatsimFlights;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\VatsimEvent;
use App\Services\FirBoundaries;
use App\Services\PassengerOptions;
use App\Support\Access;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MapController extends Controller
{
    /** How far back the live map's "More stats" can count generated itineraries: 24 hours or 7 days. */
    private const ITINERARY_STATS_HOURS = [24, 168];

    /**
     * Seconds the live map's answers are shared between everyone viewing it. The flights only change every 15
     * seconds (RecordVatsimFlights) and the map asks every 20, so each viewer would otherwise ask the database
     * the same questions again and again.
     */
    private const LIVE_CACHE_SECONDS = 10;

    /** The slower-moving panels: "More stats" and "Most travelled". */
    private const SLOW_CACHE_SECONDS = 60;

    // The four maps are one page on one Mapbox map; each URL just opens it on that view.
    public function live()
    {
        return view('maps', ['view' => 'live', 'title' => 'Live Map']);
    }

    public function pastFlights()
    {
        return view('maps', ['view' => 'past-flights', 'title' => 'All History']);
    }

    public function recent()
    {
        return view('maps', ['view' => 'recent', 'title' => 'Last 8 Weeks']);
    }

    public function heatmap()
    {
        return view('maps', ['view' => 'heatmap', 'title' => 'Heatmap']);
    }

    /**
     * VATPAC's FIR boundaries only, not the whole ~2MB world dataset.
     */
    public function firBoundaries(FirBoundaries $firBoundaries): JsonResponse
    {
        $features = array_values(array_filter(
            $firBoundaries->geoJson()['features'],
            fn (array $feature) => ($feature['properties']['division'] ?? null) === 'VATPAC'
        ));

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    public function liveFlights()
    {
        // On-ground sessions too, not just airborne ones.
        // The server's time, outside the shared answer: with positions_at it tells the map how old the positions are
        return $this->cachedJson('flights', self::LIVE_CACHE_SECONDS, fn () => $this->buildLiveFlights())
            ->header('X-Served-At', (string) now()->getTimestamp());
    }

    /**
     * Every tracked flight, with how many are on board by where they're going. Names are left to flightManifest,
     * asked for only when someone opens a flight's passenger list.
     */
    private function buildLiveFlights(): array
    {
        $sessions = FlightSession::onNetwork()->whereIn('status', ['airborne', 'on_ground'])
            ->whereNotNull('lat')
            ->whereNotNull('lon')
            ->get();

        $onBoard = Passenger::where('status', 'boarded')
            ->whereIn('boarded_flight_session_id', $sessions->pluck('id'))
            ->groupBy('boarded_flight_session_id', 'destination_icao')
            ->get(['boarded_flight_session_id', 'destination_icao', DB::raw('count(*) as n')])
            ->groupBy('boarded_flight_session_id');

        // Same FALLBACK_MAX_PAX as boarding, so the map's fill agrees with it.
        $capacityByType = AircraftType::pluck('max_pax', 'icao_type');

        $features = $sessions->map(function (FlightSession $session) use ($capacityByType, $onBoard) {
            $byDestination = ($onBoard[$session->id] ?? collect())->mapWithKeys(fn ($row) => [$row->destination_icao => (int) $row->n]);

            return [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [(float) $session->lon, (float) $session->lat],
                ],
                'properties' => [
                    'callsign' => $session->callsign,
                    'dep' => $session->dep,
                    'arr' => $session->arr,
                    'aircraft' => $session->aircraft_icao,
                    'altitude' => $session->altitude,
                    'groundspeed' => $session->groundspeed,
                    'heading' => (float) ($session->heading ?? 0),
                    'status' => $session->status,
                    // Where it's taxiing in with its passengers still on board
                    'landed_icao' => $session->landed_at !== null ? $session->landed_icao : null,
                    'connected_on_ground' => (bool) $session->connected_on_ground,
                    'capacity' => $capacityByType[$session->aircraft_icao] ?? AircraftType::FALLBACK_MAX_PAX,
                    'session_id' => $session->id,
                    'manifest_count' => $byDestination->sum(),
                    'manifest_by_destination_json' => json_encode($byDestination->isEmpty() ? new \stdClass : $byDestination),
                ],
            ];
        })->values();

        return [
            'type' => 'FeatureCollection',
            // When the positions are from, so the map can move aircraft on from there and say when they've stopped coming
            'positions_at' => Cache::get(RecordVatsimFlights::LAST_POLL_KEY)['positions_at'] ?? null,
            'features' => $features,
        ];
    }

    /**
     * Who is on board one flight, for its passenger list.
     */
    public function flightManifest(FlightSession $session): JsonResponse
    {
        return response()->json($session->boardedPassengers()->with('name')->get(['id', 'name_id', 'destination_icao', 'boarded_flight_session_id'])
            ->map(fn (Passenger $p) => [
                'id' => $p->id,
                'name' => $p->name?->full_name ?? "Passenger #{$p->id}",
                'destination' => $p->destination_icao,
            ])->values());
    }

    /**
     * The JSON $build gives, kept for $seconds and shared between everyone viewing the map.
     */
    private function cachedJson(string $key, int $seconds, Closure $build): Response
    {
        $json = Cache::store(config('passengers.live_map_cache_store'))->remember("live-map:{$key}", $seconds, function () use ($build) {
            $data = $build();

            return $data instanceof JsonResponse ? $data->getContent() : json_encode($data);
        });

        return response($json, 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Live departures and arrivals per airport, plus airports with only
     * waiting passengers.
     */
    public function liveAirports()
    {
        return $this->cachedJson('airports', self::LIVE_CACHE_SECONDS, fn () => $this->buildLiveAirports());
    }

    private function buildLiveAirports(): JsonResponse
    {
        $depCounts = FlightSession::onNetwork()->whereNotNull('dep')->select('dep', DB::raw('count(*) as cnt'))->groupBy('dep')->pluck('cnt', 'dep');
        $arrCounts = FlightSession::onNetwork()->whereNotNull('arr')->select('arr', DB::raw('count(*) as cnt'))->groupBy('arr')->pluck('cnt', 'arr');
        $paxIcaos = Passenger::where('status', 'waiting')->distinct()->pluck('current_icao');

        return $this->airportFeatureCollection($depCounts, $arrCounts, $paxIcaos);
    }

    /**
     * "More stats": passengers generated in the last ?hours (24 or 168), by where they are now.
     */
    public function liveItineraryStats(Request $request)
    {
        $hours = in_array((int) $request->query('hours'), self::ITINERARY_STATS_HOURS, true) ? (int) $request->query('hours') : self::ITINERARY_STATS_HOURS[0];

        return $this->cachedJson("itinerary-stats:{$hours}", self::SLOW_CACHE_SECONDS, function () use ($hours) {
            // Only waiting passengers need telling apart by whether they've flown: a check per row, not the whole history
            $hasFlown = 'exists (select 1 from passenger_flight_history h where h.passenger_id = p.id)';

            $row = DB::table('passengers as p')
                ->where('p.generated_at', '>=', now()->subHours($hours))
                ->selectRaw('count(*) as generated')
                ->selectRaw("sum(case when p.status = 'completed' then 1 else 0 end) as completed")
                ->selectRaw("sum(case when p.status = 'waiting' and {$hasFlown} then 1 else 0 end) as at_stop")
                ->selectRaw("sum(case when p.status = 'boarded' then 1 else 0 end) as on_flight")
                ->selectRaw("sum(case when p.status = 'waiting' and not {$hasFlown} then 1 else 0 end) as not_started")
                ->selectRaw("sum(case when p.status = 'stranded' then 1 else 0 end) as stranded")
                ->selectRaw("sum(case when p.status = 'cancelled' then 1 else 0 end) as cancelled")
                ->first();

            return ['hours' => $hours] + array_map('intval', (array) $row);
        });
    }

    /**
     * Waiting passengers per airport, by destination; live.js merges it onto the airports.
     */
    public function livePassengers()
    {
        return $this->cachedJson('passengers', self::LIVE_CACHE_SECONDS, fn () => $this->buildLivePassengers());
    }

    private function buildLivePassengers(): JsonResponse
    {
        $rows = Passenger::where('status', 'waiting')
            ->select('current_icao', 'destination_icao', DB::raw('count(*) as cnt'), DB::raw('sum(case when vatsim_event_id is null then 0 else 1 end) as event_cnt'))
            ->groupBy('current_icao', 'destination_icao')
            ->get();

        $tierByIcao = Airport::whereIn('icao', $rows->pluck('destination_icao')->unique())->pluck('tier', 'icao');

        $byAirport = [];

        foreach ($rows as $row) {
            $byAirport[$row->current_icao]['total'] = ($byAirport[$row->current_icao]['total'] ?? 0) + $row->cnt;
            $byAirport[$row->current_icao]['byDestination'][] = [
                'icao' => $row->destination_icao,
                'tier' => $tierByIcao[$row->destination_icao] ?? null,
                'count' => (int) $row->cnt,
                'event' => (int) $row->event_cnt,
            ];
        }

        $airports = $this->airportsWithCoords(array_keys($byAirport));

        $features = $airports->map(fn (Airport $airport) => $this->airportFeature($airport, [
            'passengers_json' => json_encode($byAirport[$airport->icao]),
        ]))->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /**
     * The live map's Events section: each VATSIM event from a day before it starts until its unflown passengers are
     * cancelled, with every trip's passengers by how they've got on - what's left to fly at a glance.
     */
    public function liveEvents()
    {
        return $this->cachedJson('events', self::LIVE_CACHE_SECONDS, fn () => $this->buildLiveEvents());
    }

    private function buildLiveEvents(): JsonResponse
    {
        $now = now();
        $events = VatsimEvent::whereNull('cancelled_at')
            ->where('start_at', '<=', $now->copy()->addDay())
            ->where('end_at', '>', $now->copy()->subHours((int) config('passengers.events.cancel_hours_after')))
            ->orderBy('start_at')
            ->get();

        if ($events->isEmpty()) {
            return response()->json(['events' => []]);
        }

        // A trip is its passengers' first departure: where they wait until they fly, then their first leg's dep
        // Their first leg is their lowest history id (legs are recorded as they land)
        $firstLegIds = DB::table('passenger_flight_history as fh')
            ->join('passengers as ep', 'ep.id', '=', 'fh.passenger_id')
            ->whereIn('ep.vatsim_event_id', $events->pluck('id'))
            ->select(DB::raw('min(fh.id) as id'))
            ->groupBy('fh.passenger_id');
        $firstDep = DB::table('passenger_flight_history as first')
            ->joinSub($firstLegIds, 'fl', 'fl.id', '=', 'first.id')
            ->select('first.passenger_id', 'first.dep');
        // Each passenger's trip first, then counted: grouping on plain columns, as MySQL's ONLY_FULL_GROUP_BY wants
        // (it merges h into this query, so a coalesce in GROUP BY no longer matches the one selected)
        $byPassenger = DB::table('passengers as p')
            ->leftJoinSub($firstDep, 'h', 'h.passenger_id', '=', 'p.id')
            ->whereIn('p.vatsim_event_id', $events->pluck('id'))
            ->select(['p.vatsim_event_id', DB::raw('coalesce(h.dep, p.current_icao) as dep'), 'p.destination_icao', 'p.status']);
        $counts = DB::query()->fromSub($byPassenger, 't')
            ->groupBy('t.vatsim_event_id', 't.dep', 't.destination_icao', 't.status')
            ->get(['t.vatsim_event_id', 't.dep', 't.destination_icao', 't.status', DB::raw('count(*) as n')])
            ->groupBy('vatsim_event_id');

        return response()->json(['events' => $events->map(function (VatsimEvent $event) use ($counts, $now) {
            $byTrip = [];

            foreach ($counts[$event->id] ?? [] as $row) {
                $byTrip[$row->dep.'|'.$row->destination_icao][$row->status] = (int) $row->n;
            }

            $trips = collect($event->trips)->map(function (array $trip) use ($byTrip, $event) {
                $c = $byTrip[$trip['dep'].'|'.$trip['arr']] ?? [];

                return [
                    'dep' => $trip['dep'],
                    'arr' => $trip['arr'],
                    'route' => $trip['route'],
                    'target' => $trip['target'],
                    'generated' => (int) ($event->generated[$trip['dep'].'|'.$trip['arr']] ?? 0),
                    'waiting' => $c['waiting'] ?? 0,
                    'boarded' => $c['boarded'] ?? 0,
                    'completed' => $c['completed'] ?? 0,
                    'cancelled' => ($c['cancelled'] ?? 0) + ($c['stranded'] ?? 0),
                ];
            })->sortByDesc('waiting')->values();

            $sum = fn (string $key) => $trips->sum($key);

            return [
                'id' => $event->id,
                'name' => $event->name,
                'link' => $event->link,
                'phase' => $event->phase($now),
                'generate_from' => $event->generateFrom()->toIso8601ZuluString(),
                'boardable_from' => $event->boardableFrom()->toIso8601ZuluString(),
                'start_at' => $event->start_at->toIso8601ZuluString(),
                'end_at' => $event->end_at->toIso8601ZuluString(),
                'cancels_at' => $event->cancelsAt()->toIso8601ZuluString(),
                'totals' => [
                    'target' => $sum('target'),
                    'generated' => $sum('generated'),
                    'waiting' => $sum('waiting'),
                    'boarded' => $sum('boarded'),
                    'completed' => $sum('completed'),
                    'cancelled' => $sum('cancelled'),
                ],
                'trips' => $trips,
            ];
        })->values()]);
    }

    /**
     * "Most travelled": the 50 active passengers who have taken the most flights.
     */
    public function liveMostTravelled()
    {
        return $this->cachedJson('most-travelled', self::SLOW_CACHE_SECONDS, function () {
            // Counted from the flights flown, then the 50 named: not a count for every active passenger
            $top = DB::table('passenger_flight_history as h')
                ->join('passengers as p', 'p.id', '=', 'h.passenger_id')
                ->whereNotIn('p.status', Passenger::ENDED_STATUSES)
                ->groupBy('h.passenger_id')
                ->orderByDesc('flights')
                ->orderBy('h.passenger_id')
                ->limit(50)
                ->get(['h.passenger_id', DB::raw('count(*) as flights')])
                ->pluck('flights', 'passenger_id');

            $passengers = Passenger::with('name')->whereIn('id', $top->keys())->get()->keyBy('id');

            return $top->map(fn ($flights, $id) => [
                'id' => (int) $id,
                'name' => $passengers->get($id)?->name?->full_name ?? "Passenger #{$id}",
                'flights' => (int) $flights,
                'destination' => $passengers->get($id)?->destination_icao,
                'status' => $passengers->get($id)?->status,
            ])->values();
        });
    }

    /**
     * A random passenger waiting here, optionally bound for ?destination.
     */
    public function randomPassenger(Request $request, string $icao): JsonResponse
    {
        $destination = strtoupper((string) $request->query('destination', ''));

        $id = Passenger::where('status', 'waiting')
            ->where('current_icao', strtoupper($icao))
            ->when($destination !== '', fn ($q) => $q->where('destination_icao', $destination))
            ->inRandomOrder()
            ->value('id');

        abort_if($id === null, 404, 'Nobody is waiting there.');

        return response()->json(['id' => $id]);
    }

    /**
     * Every direct and connecting option a waiting passenger has (PassengerOptions).
     */
    public function passengerOptions(Passenger $passenger, PassengerOptions $options): JsonResponse
    {
        abort_unless($passenger->status === 'waiting', 422, 'Only a waiting passenger has options to weigh.');

        return response()->json($options->for($passenger));
    }

    /**
     * A passenger and their journey so far. Origin is the first leg's
     * departure, as origin_icao moves on at each stop.
     */
    public function passengerDetail(Passenger $passenger): JsonResponse
    {
        $passenger->load(['name', 'history' => fn ($q) => $q->orderBy('landed_at'), 'boardedSession']);

        $origin = $passenger->history->first()->dep ?? $passenger->origin_icao;
        $session = $passenger->status === 'boarded' ? $passenger->boardedSession : null;

        // Coordinates for every airport on the route, as the map may not have them.
        $icaos = array_values(array_unique(array_filter([
            $origin, $passenger->destination_icao, $passenger->current_icao, $session?->arr,
            ...$passenger->history->pluck('dep')->all(), ...$passenger->history->pluck('arr')->all(),
        ])));
        $coords = Airport::whereIn('icao', $icaos)
            ->where(fn ($q) => $q->where('lat', '!=', 0)->orWhere('lon', '!=', 0))
            ->get(['icao', 'lat', 'lon'])
            ->mapWithKeys(fn (Airport $a) => [$a->icao => [(float) $a->lon, (float) $a->lat]]);

        $user = auth()->user();

        return response()->json([
            'id' => $passenger->id,
            'name' => $passenger->name?->full_name ?? "Passenger #{$passenger->id}",
            'console_url' => $user?->can(Access::VIEW_DECISIONS) ? route('console.passenger', $passenger) : null,
            'options_url' => $user?->can(Access::EXPLORE_PASSENGERS) && $passenger->status === 'waiting' ? route('live.passengers.options', $passenger) : null,
            'coords' => $coords,
            'flight' => $session === null ? null : [
                'callsign' => $session->callsign,
                'dep' => $passenger->current_icao,
                'arr' => $session->arr,
                'aircraft_icao' => $session->aircraft_icao,
                'airborne' => $session->status === 'airborne',
                'landed_icao' => $session->landed_at !== null ? $session->landed_icao : null,
                'position' => $session->lat !== null && $session->lon !== null ? [(float) $session->lon, (float) $session->lat] : null,
            ],
            'origin' => $origin,
            'destination' => $passenger->destination_icao,
            'current_icao' => $passenger->current_icao,
            'status' => $passenger->status,
            'generated_at' => $passenger->generated_at,
            'last_movement_at' => $passenger->last_movement_at,
            'history' => $passenger->history->map(fn ($leg) => [
                'callsign' => $leg->callsign,
                'dep' => $leg->dep,
                'arr' => $leg->arr,
                'aircraft_icao' => $leg->aircraft_icao,
                'departed_at' => $leg->departed_at,
                'landed_at' => $leg->landed_at,
            ]),
        ]);
    }

    /**
     * Recorded flights per airport, by the rerouted dep/arr.
     */
    public function pastAirports(): JsonResponse
    {
        return $this->airportStats(null);
    }

    /**
     * Same as pastAirports, windowed to the trailing 8 weeks - see recent().
     */
    public function recentAirports(): JsonResponse
    {
        return $this->airportStats($this->recentSince());
    }

    private function airportStats(?Carbon $since): JsonResponse
    {
        $flights = Flight::whereNotNull('dep')->whereNotNull('arr')
            ->when($since, fn ($q) => $q->where('landed_at', '>=', $since))
            ->get(['dep', 'arr', 'original_dep', 'original_arr']);

        $stats = [];

        foreach ($flights as $flight) {
            $stats[$flight->dep] ??= ['dep' => 0, 'arr' => 0, 'depRerouted' => 0, 'arrRerouted' => 0];
            $stats[$flight->dep]['dep']++;

            if ($flight->original_dep !== null && $flight->original_dep !== $flight->dep) {
                $stats[$flight->dep]['depRerouted']++;
            }

            $stats[$flight->arr] ??= ['dep' => 0, 'arr' => 0, 'depRerouted' => 0, 'arrRerouted' => 0];
            $stats[$flight->arr]['arr']++;

            if ($flight->original_arr !== null && $flight->original_arr !== $flight->arr) {
                $stats[$flight->arr]['arrRerouted']++;
            }
        }

        $airports = $this->airportsWithCoords(array_keys($stats));

        $features = $airports->map(function (Airport $airport) use ($stats) {
            $s = $stats[$airport->icao];

            return $this->airportFeature($airport, [
                'departures' => $s['dep'],
                'arrivals' => $s['arr'],
                'total' => $s['dep'] + $s['arr'],
                'departuresRerouted' => $s['depRerouted'],
                'arrivalsRerouted' => $s['arrRerouted'],
            ]);
        })->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /**
     * One line per airport pair, with counts each way and the filed pairs rerouted into it.
     */
    public function pastRoutes(): JsonResponse
    {
        return $this->routeStats(null);
    }

    /**
     * Same as pastRoutes, windowed to the trailing 8 weeks - see recent().
     */
    public function recentRoutes(): JsonResponse
    {
        return $this->routeStats($this->recentSince());
    }

    private function routeStats(?Carbon $since): JsonResponse
    {
        $flights = Flight::whereNotNull('dep')->whereNotNull('arr')
            ->whereColumn('dep', '!=', 'arr')
            ->when($since, fn ($q) => $q->where('landed_at', '>=', $since))
            ->get(['dep', 'arr', 'original_dep', 'original_arr']);

        $routes = [];

        foreach ($flights as $flight) {
            $pair = [$flight->dep, $flight->arr];
            sort($pair);
            $key = implode('|', $pair);

            $routes[$key] ??= ['a' => $pair[0], 'b' => $pair[1], 'count' => 0, 'aToB' => 0, 'bToA' => 0, 'reroutes' => []];
            $routes[$key]['count']++;
            $routes[$key][$flight->dep === $routes[$key]['a'] ? 'aToB' : 'bToA']++;

            $originalDep = $flight->original_dep ?? $flight->dep;
            $originalArr = $flight->original_arr ?? $flight->arr;

            if ($originalDep !== $flight->dep || $originalArr !== $flight->arr) {
                $origPair = [$originalDep, $originalArr];
                sort($origPair);
                $origKey = implode('|', $origPair);

                if ($origKey !== $key) {
                    $routes[$key]['reroutes'][$origKey] ??= ['a' => $origPair[0], 'b' => $origPair[1], 'count' => 0];
                    $routes[$key]['reroutes'][$origKey]['count']++;
                }
            }
        }

        $icaos = collect($routes)->flatMap(fn ($r) => [$r['a'], $r['b']])->unique();
        $coords = $this->airportsWithCoords($icaos)->keyBy('icao');

        $features = collect($routes)
            ->filter(fn ($r) => $coords->has($r['a']) && $coords->has($r['b']))
            ->map(fn ($r) => [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'LineString',
                    'coordinates' => $this->antimeridianSafeLine(
                        (float) $coords[$r['a']]->lon,
                        (float) $coords[$r['a']]->lat,
                        (float) $coords[$r['b']]->lon,
                        (float) $coords[$r['b']]->lat,
                    ),
                ],
                'properties' => [
                    'airport_a' => $r['a'],
                    'airport_b' => $r['b'],
                    'count' => $r['count'],
                    'a_to_b' => $r['aToB'],
                    'b_to_a' => $r['bToA'],
                    'reroutes' => array_values($r['reroutes']),
                ],
            ])
            ->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /**
     * The Recent map's cutoff: the same window as airport tiers.
     */
    private function recentSince(): Carbon
    {
        return Carbon::now()->subWeeks(CalculateAirportTiers::WINDOW_WEEKS);
    }

    /**
     * @param  Collection<int, string>|array<int, string>  $icaos
     * @return Collection<int, Airport>
     */
    private function airportsWithCoords($icaos)
    {
        // 0,0 means coordinates unknown.
        return Airport::whereIn('icao', $icaos)
            ->where(fn ($q) => $q->where('lat', '!=', 0)->orWhere('lon', '!=', 0))
            ->get(['icao', 'name', 'lat', 'lon', 'tier', 'movements_8w']);
    }

    /**
     * A two-point line with the second longitude shifted within 180° of the
     * first, so a route across the antimeridian isn't drawn the long way.
     */
    private function antimeridianSafeLine(float $lonA, float $latA, float $lonB, float $latB): array
    {
        $lonB -= round(($lonB - $lonA) / 360) * 360;

        return [[$lonA, $latA], [$lonB, $latB]];
    }

    private function airportFeature(Airport $airport, array $properties): array
    {
        return [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'Point',
                'coordinates' => [(float) $airport->lon, (float) $airport->lat],
            ],
            'properties' => array_merge([
                'icao' => $airport->icao,
                'name' => $airport->name,
                'tier' => $airport->tier,
                'movements_8w' => $airport->movements_8w,
            ], $properties),
        ];
    }

    private function airportFeatureCollection($depCounts, $arrCounts, $extraIcaos = null): JsonResponse
    {
        $icaos = $depCounts->keys()->merge($arrCounts->keys())->merge($extraIcaos ?? [])->unique();
        $airports = $this->airportsWithCoords($icaos);

        $features = $airports->map(function (Airport $airport) use ($depCounts, $arrCounts) {
            $dep = $depCounts[$airport->icao] ?? 0;
            $arr = $arrCounts[$airport->icao] ?? 0;

            return $this->airportFeature($airport, [
                'departures' => $dep,
                'arrivals' => $arr,
                'total' => $dep + $arr,
            ]);
        })->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }
}
