<?php

namespace App\Http\Controllers;

use App\Jobs\CalculateAirportTiers;
use App\Jobs\RecalculateFlightReroutes;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Providers\AppServiceProvider;
use App\Services\FirBoundaries;
use App\Services\PassengerOptions;
use App\Services\VatSysPerformanceDataset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MapController extends Controller
{
    /** How far back the live map's "More stats" counts generated itineraries. */
    private const ITINERARY_STATS_HOURS = 24;

    public function live()
    {
        return view('live');
    }

    public function pastFlights()
    {
        return view('past-flights');
    }

    /**
     * Same shape as the All History map, but windowed to the trailing
     * 8 weeks (the same window CalculateAirportTiers uses) rather than
     * all-time, and with tier-styled airport icons matching the live map.
     */
    public function recent()
    {
        return view('recent');
    }

    public function heatmap()
    {
        return view('heatmap');
    }

    /**
     * VATSpy's FIR/sector boundary polygons, filtered down to the VATPAC
     * division only - the FIRs actually shown on our maps - rather than the
     * full ~2MB worldwide dataset (see FirBoundaries for the fetch/cache).
     */
    public function firBoundaries(FirBoundaries $firBoundaries): JsonResponse
    {
        $features = array_values(array_filter(
            $firBoundaries->geoJson()['features'],
            fn (array $feature) => ($feature['properties']['division'] ?? null) === 'VATPAC'
        ));

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    public function liveFlights(): JsonResponse
    {
        // Includes on-ground sessions (parked/taxiing, pre-departure) as
        // well as airborne ones, so a flight sitting on the ground with a
        // waiting/boarding manifest and a known destination is visible on
        // the map, not just flights already in the air.
        $sessions = FlightSession::whereIn('status', ['airborne', 'on_ground'])
            ->whereNotNull('lat')
            ->whereNotNull('lon')
            ->with('boardedPassengers.name')
            ->get(['id', 'callsign', 'dep', 'arr', 'aircraft_icao', 'altitude', 'groundspeed', 'heading', 'lat', 'lon', 'status', 'connected_on_ground']);

        // Keyed lookup rather than one query per session - same fallback
        // AircraftType::FALLBACK_MAX_PAX PassengerBoardingEngine uses, so
        // the map's "fill" always agrees with what boarding actually used.
        $capacityByType = AircraftType::pluck('max_pax', 'icao_type');

        $features = $sessions->map(function (FlightSession $session) use ($capacityByType) {
            $manifest = $session->boardedPassengers->map(fn (Passenger $p) => [
                'id' => $p->id,
                'name' => $p->name?->full_name ?? "Passenger #{$p->id}",
                'destination' => $p->destination_icao,
            ])->values();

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
                    'connected_on_ground' => (bool) $session->connected_on_ground,
                    'capacity' => $capacityByType[$session->aircraft_icao] ?? AircraftType::FALLBACK_MAX_PAX,
                    'manifest_count' => $manifest->count(),
                    'manifest_json' => json_encode($manifest),
                ],
            ];
        })->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /**
     * Per-airport counts of currently in-progress sessions (on the ground
     * awaiting departure, or airborne) - how much live traffic is
     * going/coming from each airport right now. Also includes any airport
     * with waiting passengers but no live pilot activity, so those airports
     * still appear on the map (with zero flight counts).
     */
    public function liveAirports(): JsonResponse
    {
        $depCounts = FlightSession::whereNotNull('dep')->select('dep', DB::raw('count(*) as cnt'))->groupBy('dep')->pluck('cnt', 'dep');
        $arrCounts = FlightSession::whereNotNull('arr')->select('arr', DB::raw('count(*) as cnt'))->groupBy('arr')->pluck('cnt', 'arr');
        $paxIcaos = Passenger::where('status', 'waiting')->distinct()->pluck('current_icao');

        return $this->airportFeatureCollection($depCounts, $arrCounts, $paxIcaos);
    }

    /**
     * The live map's "More stats": every itinerary generated in the last ITINERARY_STATS_HOURS, by where it is now -
     * reached its destination, at a stop part way (waiting, with a flight already taken), on a flight (boarded),
     * still waiting to start, stranded or cancelled.
     */
    public function liveItineraryStats(): JsonResponse
    {
        $since = now()->subHours(self::ITINERARY_STATS_HOURS);
        $flown = DB::table('passenger_flight_history')->select('passenger_id')->distinct();

        $row = DB::table('passengers as p')
            ->leftJoinSub($flown, 'h', 'h.passenger_id', '=', 'p.id')
            ->where('p.generated_at', '>=', $since)
            ->selectRaw('count(*) as generated')
            ->selectRaw("sum(case when p.status = 'completed' then 1 else 0 end) as completed")
            ->selectRaw("sum(case when p.status = 'waiting' and h.passenger_id is not null then 1 else 0 end) as at_stop")
            ->selectRaw("sum(case when p.status = 'boarded' then 1 else 0 end) as on_flight")
            ->selectRaw("sum(case when p.status = 'waiting' and h.passenger_id is null then 1 else 0 end) as not_started")
            ->selectRaw("sum(case when p.status = 'stranded' then 1 else 0 end) as stranded")
            ->selectRaw("sum(case when p.status = 'cancelled' then 1 else 0 end) as cancelled")
            ->first();

        return response()->json(['hours' => self::ITINERARY_STATS_HOURS] + array_map('intval', (array) $row));
    }

    /**
     * Per-airport waiting-passenger aggregates - total count and a
     * destination breakdown - for the live map's passenger layer. Merged
     * client-side onto the airports GeoJSON feature by icao (see live.js).
     */
    public function livePassengers(): JsonResponse
    {
        $rows = Passenger::where('status', 'waiting')
            ->select('current_icao', 'destination_icao', DB::raw('count(*) as cnt'))
            ->groupBy('current_icao', 'destination_icao')
            ->get();

        $tierByIcao = Airport::whereIn('icao', $rows->pluck('destination_icao')->unique())->pluck('tier', 'icao');

        $byAirport = [];

        foreach ($rows as $row) {
            $byAirport[$row->current_icao]['total'] = ($byAirport[$row->current_icao]['total'] ?? 0) + $row->cnt;
            $byAirport[$row->current_icao]['byDestination'][] = [
                'icao' => $row->destination_icao,
                'tier' => $tierByIcao[$row->destination_icao] ?? null,
                'count' => $row->cnt,
            ];
        }

        $airports = $this->airportsWithCoords(array_keys($byAirport));

        $features = $airports->map(fn (Airport $airport) => $this->airportFeature($airport, [
            'passengers_json' => json_encode($byAirport[$airport->icao]),
        ]))->values();

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /**
     * The 50 currently-active passengers (still waiting or boarded - not
     * completed/stranded) who've taken the most flights since being
     * generated, for the live map's minimisable "Most travelled" side
     * panel. Ranked by completed-leg count, not time waited or distance -
     * a passenger who's connected through several flights is the
     * interesting one to watch, regardless of how far any single leg was.
     */
    public function liveMostTravelled(): JsonResponse
    {
        $passengers = Passenger::whereNotIn('status', Passenger::ENDED_STATUSES)
            ->withCount('history')
            ->having('history_count', '>', 0)
            ->orderByDesc('history_count')
            ->with('name')
            ->limit(50)
            ->get();

        return response()->json($passengers->map(fn (Passenger $p) => [
            'id' => $p->id,
            'name' => $p->name?->full_name ?? "Passenger #{$p->id}",
            'flights' => $p->history_count,
            'destination' => $p->destination_icao,
            'status' => $p->status,
        ]));
    }

    /**
     * A single passenger's identity, current status, and ordered journey
     * history so far - shown when a passenger is clicked on the live map.
     *
     * The displayed "origin" is the passenger's true starting airport (the
     * first completed leg's departure, if any) rather than
     * Passenger::$origin_icao, which rolls forward to the current leg's
     * base at every interim stop - see PassengerBoardingEngine::handleLegCompleted.
     */
    /**
     * A passenger waiting at this airport picked at random, optionally only those bound for ?destination - so a
     * developer can open one from an airport's popup. Developers only (see routes/web.php).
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
     * Every direct and connecting option a waiting passenger has from where they are - see PassengerOptions.
     * Developers only (see routes/web.php).
     */
    public function passengerOptions(Passenger $passenger, PassengerOptions $options): JsonResponse
    {
        abort_unless($passenger->status === 'waiting', 422, 'Only a waiting passenger has options to weigh.');

        return response()->json($options->for($passenger));
    }

    public function passengerDetail(Passenger $passenger): JsonResponse
    {
        $passenger->load(['name', 'history' => fn ($q) => $q->orderBy('landed_at'), 'boardedSession']);

        $origin = $passenger->history->first()->dep ?? $passenger->origin_icao;
        $session = $passenger->status === 'boarded' ? $passenger->boardedSession : null;

        // Every airport the route on the map touches, so it can be drawn even where an airport has no live
        // traffic (the map only has coordinates for airports in its current data).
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
            'console_url' => $user?->can(AppServiceProvider::CONSOLE_ATTRIBUTE) ? route('console.passenger', $passenger) : null,
            'options_url' => $user?->can('developer') && $passenger->status === 'waiting' ? route('live.passengers.options', $passenger) : null,
            'coords' => $coords,
            'flight' => $session === null ? null : [
                'callsign' => $session->callsign,
                'dep' => $passenger->current_icao,
                'arr' => $session->arr,
                'aircraft_icao' => $session->aircraft_icao,
                'airborne' => $session->status === 'airborne',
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
     * Per-airport counts of completed, historically-recorded flights, using
     * the (possibly rerouted) dep/arr - not the originally-observed values.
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
     * One LineString per unique airport pair (both directions combined),
     * using the (possibly rerouted) dep/arr, with a directional breakdown
     * (a->b vs b->a) and a breakdown of any originally-observed pairs that
     * got rerouted into this one.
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
     * Monitoring page: how many flights have had their dep/arr rerouted,
     * grouped by (original icao -> current icao).
     */
    public function changes()
    {
        $flights = Flight::where(function ($q) {
            $q->whereColumn('original_dep', '!=', 'dep')->orWhereColumn('original_arr', '!=', 'arr');
        })->get(['dep', 'arr', 'original_dep', 'original_arr']);

        $changes = [];

        foreach ($flights as $flight) {
            if ($flight->original_dep !== null && $flight->original_dep !== $flight->dep) {
                $key = "{$flight->original_dep}|{$flight->dep}";
                $changes[$key] ??= ['from' => $flight->original_dep, 'to' => $flight->dep, 'count' => 0];
                $changes[$key]['count']++;
            }

            if ($flight->original_arr !== null && $flight->original_arr !== $flight->arr) {
                $key = "{$flight->original_arr}|{$flight->arr}";
                $changes[$key] ??= ['from' => $flight->original_arr, 'to' => $flight->arr, 'count' => 0];
                $changes[$key]['count']++;
            }
        }

        $changes = collect($changes)->sortByDesc('count')->values();

        return view('past-flights-changes', ['changes' => $changes]);
    }

    /**
     * Re-applies the current international_destinations list to every
     * already-recorded flight, so adding/removing curated hubs takes effect
     * on historical data too, not just newly-recorded flights.
     */
    public function recalculateChanges(): RedirectResponse
    {
        RecalculateFlightReroutes::dispatchSync();

        return redirect()->route('past-flights.changes')->with('status', 'Reroutes recalculated against the current international destinations list.');
    }

    /**
     * Monitoring page: every aircraft type seen in recorded flight history,
     * most-flown first, plus the last vatSys Performance.xml coverage check
     * (see VatSysPerformanceDataset).
     */
    public function aircraftTypes(VatSysPerformanceDataset $dataset)
    {
        $types = $this->aircraftTypeCounts();

        return view('aircraft-types', [
            'types' => $types,
            'totalFlights' => $types->sum('flights'),
            'maxFlights' => $types->max('flights'),
            'lastCheck' => $dataset->lastCheck(),
        ]);
    }

    /**
     * Runs the Performance.xml coverage check on demand. A fetch or parse
     * failure reports back on the page rather than 500ing - this reaches
     * out to GitHub, so being unreachable is a normal outcome, not a bug.
     */
    public function checkAircraftTypes(VatSysPerformanceDataset $dataset): RedirectResponse
    {
        $counts = $this->aircraftTypeCounts()->pluck('flights', 'icao')->all();

        try {
            $result = $dataset->check($counts);
        } catch (\Throwable $e) {
            return redirect()->route('aircraft-types')
                ->with('error', 'Could not check Performance.xml: '.$e->getMessage());
        }

        $missing = count($result['missing']);

        return redirect()->route('aircraft-types')->with('status', $missing === 0
            ? 'All '.$result['observed_types'].' recorded types are covered by Performance.xml.'
            : $missing.' of '.$result['observed_types'].' recorded types are missing from Performance.xml.');
    }

    /**
     * Flight history grouped by filed aircraft type, most-flown first, with
     * equal counts falling back to alphabetical so the long tail of
     * one-flight types holds a stable order between loads. Names come from
     * our own aircraft_types rows where we have one - a filed type we've
     * never seen before simply has no name to show (see
     * RecordVatsimFlights::resolveAircraftType).
     *
     * @return Collection<int, array{icao: string, name: ?string, flights: int}>
     */
    private function aircraftTypeCounts()
    {
        $names = AircraftType::pluck('name', 'icao_type');

        return Flight::select('aircraft_icao', DB::raw('count(*) as flights'))
            ->whereNotNull('aircraft_icao')
            ->where('aircraft_icao', '!=', '')
            ->groupBy('aircraft_icao')
            ->orderByDesc('flights')
            ->orderBy('aircraft_icao')
            ->get()
            ->map(fn ($row) => [
                'icao' => $row->aircraft_icao,
                'name' => $names[$row->aircraft_icao] ?? null,
                'flights' => (int) $row->flights,
            ]);
    }

    /**
     * The cutoff used by the Recent map - kept in lockstep with
     * CalculateAirportTiers's own window rather than a separately
     * hardcoded number, so "recent" always means the same thing as a
     * airport's tier.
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
        // lat=0 AND lon=0 together is the "unresolved coordinates" sentinel
        // set by RecordVatsimFlights::resolveAirport() - exclude those.
        return Airport::whereIn('icao', $icaos)
            ->where(fn ($q) => $q->where('lat', '!=', 0)->orWhere('lon', '!=', 0))
            ->get(['icao', 'name', 'lat', 'lon', 'tier', 'movements_8w']);
    }

    /**
     * A straight two-point line, with the second point's longitude shifted
     * by a multiple of 360 so it's within 180deg of the first. Mapbox GL
     * draws LineStrings using the raw longitudes given, so a route between
     * e.g. lon 179 and lon -179 (a short hop across the antimeridian) would
     * otherwise be drawn the "long way" - stretching across the entire map.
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
