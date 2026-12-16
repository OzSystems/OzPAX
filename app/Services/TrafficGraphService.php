<?php

namespace App\Services;

use App\Jobs\CalculateAirportTiers;
use App\Models\Airport;
use App\Models\InternationalDestination;
use App\Support\GreatCircle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds a directed, weighted departure -> arrival traffic graph from the
 * trailing CalculateAirportTiers::WINDOW_WEEKS of completed flights, and
 * answers "how plausible is a connection from A to B" via a maximum-
 * bottleneck ("widest path") search: the strongest available connection's
 * weakest link, not a sum or product of hops. A→B→C is only as good as its
 * worst leg, and when several connecting paths exist, the best one wins -
 * e.g. if B→D sees 20 flights/8wk and C→D sees 35, an A→D passenger should
 * be routed via whichever of B/C makes the stronger connection.
 *
 * Paths are capped at config('passengers.max_hops') edges. A destination
 * only "reachable" via a longer chain of historical connections isn't a
 * realistic itinerary - a passenger only ever plans one real hop at a time
 * (see PassengerBoardingEngine), so proving a route exists on paper via 5
 * chained connections that have never actually been flown back-to-back is
 * no evidence anyone could really make that trip. Beyond that cap, a
 * destination is simply treated as unreachable.
 *
 * A leg into or out of a curated international_destinations hub only
 * contributes an edge if its VATPAC-side airport is flagged
 * is_international_gateway (see computeEdgeWeights) - since every path to
 * an international destination necessarily ends with such a leg, this is
 * enough to guarantee any itinerary reaching one always transits a real
 * international gateway, without the widest-path search itself needing to
 * know or care about path membership.
 *
 * An airport below config('passengers.hop_min_tier') (a quieter tier -
 * numerically higher) is never used as an intermediate hop in any path,
 * though it remains perfectly valid as a path's start or end (see
 * hopEligibleIcaos). A quiet Tier 4/5 field having one or two strong edges
 * is common but not evidence it functions as a real connecting point - it's
 * evidence people fly there and back, not that a passenger could plausibly
 * transit through it to somewhere else entirely. Without this, a stray
 * data quirk (or just a small field's only two routes happening to align)
 * can make an implausible connection look "reachable", e.g. a passenger
 * routed via a remote Pacific strip purely because it happens to have
 * decent edges on both sides.
 *
 * No edge shorter than config('passengers.min_flight_distance_nm')
 * (great-circle) is ever added to the graph at all (see computeEdgeWeights)
 * - unlike the min_connection_flights rule below, this applies uniformly to
 * every edge including a path's direct/first leg, since a short hop like
 * YBCG->YBBN isn't a realistic passenger flight regardless of whether it's
 * flown direct or used as a connection.
 *
 * Every leg of a CONNECTING path (two or more legs) must carry at least
 * config('passengers.min_connection_flights') flights over the trailing
 * window (see extendByOneHop) - a leg only ever observed once or twice
 * isn't a connection a passenger could actually expect to catch, it's a
 * one-off. That includes the first leg: e.g. YMML->YPAD->YPDN needs both
 * YMML->YPAD and YPAD->YPDN to clear the threshold, because the passenger
 * only reaches YPAD as a connection - exactly the rule
 * PassengerBoardingEngine applies to the leg it actually boards. A direct
 * 1-hop path is exempt: YMML->YPDN flown directly is accepted at any count,
 * since a route that's ever been flown at all is a real destination in its
 * own right, not a connection anyone has to plan around. (Before, only the
 * legs after the first were checked, so passengers were generated for
 * one-stop trips whose first leg the boarding engine would never let them
 * take, and simply sat until they were stranded.)
 *

 * This is the single source of truth for route plausibility, shared by
 * GeneratePassengerItineraries (destination sampling) and
 * PassengerBoardingEngine (connection scoring) - the algorithm must never
 * be reimplemented in either place.
 */
class TrafficGraphService
{
    // Cheap enough to recompute fresh once daily (see refresh()); cached in
    // between for the boarding engine's frequent per-departure lookups.
    private const CACHE_TTL_SECONDS = 1800;

    // The all-pairs matrices (and especially the by-hop set, which holds
    // max_hops cumulative copies) can exceed MySQL's max_allowed_packet
    // (1M on a default XAMPP install) as a single database-cache row,
    // which made refresh() throw and abort the whole expiry/generation
    // job - same reason VatsimClient and FirBoundaries cache on disk.
    private const CACHE_STORE = 'file';

    // ICAO PANS-ATM's standard placeholder for "aerodrome not listed" in a
    // flight plan (vatSys shows this when a pilot's filed airport isn't
    // recognised) - not a real airport, so a leg touching it is dropped
    // entirely rather than letting it become a graph node passengers could
    // be routed to.
    private const UNKNOWN_AERODROME_ICAO = 'ZZZZ';

    private const EDGE_CACHE_KEY = 'traffic-graph:edge-weights:v6';

    private const MATRIX_CACHE_KEY = 'traffic-graph:widest-path:v6';

    private const HOP_MATRIX_CACHE_KEY = 'traffic-graph:widest-path-by-hop:v6';

    private const HOP_ELIGIBLE_CACHE_KEY = 'traffic-graph:hop-eligible-icaos:v6';

    /** @var array<string, array<string, int>>|null */
    private ?array $edgeWeights = null;

    /** @var array<string, array<string, int>>|null */
    private ?array $matrix = null;

    /** @var array<int, array<string, array<string, int>>>|null */
    private ?array $matrixByHop = null;

    /** @var array<string, true>|null */
    private ?array $hopEligibleIcaos = null;

    /** @var array<string, array<string, mixed>> waysOn results, by stop, destination, flights left and where from */
    private array $ways = [];

    /** @var array<string, array{0: float, 1: float}>|null Airport coordinates, for the closer-to-destination rule */
    private ?array $coords = null;

    /** @var array<string, float> Great-circle distances already worked out, keyed "A|B" */
    private array $distances = [];

    /**
     * Flights actually flown each way over the trailing window: A->B counts only flights that went from A to B. A
     * route flown only the other way is no service to someone going this way, so it's never a direct itinerary,
     * a connecting leg or a reason to hold out for a direct flight.
     *
     * @return array<string, array<string, int>> [fromIcao => [toIcao => flights flown from -> to]]
     */
    public function edgeWeights(): array
    {
        return $this->edgeWeights ??= Cache::store(self::CACHE_STORE)->remember(
            self::EDGE_CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => $this->computeEdgeWeights()
        );
    }

    /**
     * @return array<string, array<string, int>> Full all-pairs widest-path matrix. Absent/0 = unreachable.
     */
    public function widestPathMatrix(): array
    {
        return $this->matrix ??= Cache::store(self::CACHE_STORE)->remember(
            self::MATRIX_CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => $this->computeWidestPathMatrix($this->edgeWeights())
        );
    }

    public function widestPath(string $from, string $to): int
    {
        return $this->widestPathMatrix()[$from][$to] ?? 0;
    }

    /**
     * @return array<string, int> Every icao reachable from $from, valued by widest-path weight.
     */
    public function reachableDestinations(string $from): array
    {
        return $this->widestPathMatrix()[$from] ?? [];
    }

    /**
     * @return array<int, array<string, array<string, int>>> [hopCount => matrix], hopCount from 1 to config('passengers.max_hops'). Each matrix is cumulative - matrix[2] already contains every entry matrix[1] has, etc. (see computeWidestPathMatrix).
     */
    public function widestPathMatrixByHopCount(): array
    {
        return $this->matrixByHop ??= Cache::store(self::CACHE_STORE)->remember(
            self::HOP_MATRIX_CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => $this->computeWidestPathMatrixByHopCount($this->edgeWeights())
        );
    }

    /**
     * Every icao reachable from $from, bucketed by the SMALLEST number of
     * hops needed to reach it (1..config('passengers.max_hops')) - not by traffic-graph score.
     * A destination reachable via both a weak direct edge and a much
     * stronger 2-hop connection is still bucketed at 1 hop, since a real
     * single-flight option genuinely exists even though it isn't the
     * highest-scoring one. Used by GeneratePassengerItineraries to target a
     * realistic split of direct/one-stop/two-stop itineraries
     * (config('passengers.hop_distribution')) rather than letting the raw
     * traffic-graph score alone decide, which tends to favour whichever
     * hop count happens to have the strongest evidence regardless of how
     * many flights a passenger would actually need.
     *
     * @return array<int, array<string, int>> [hopCount => [icao => widest-path weight at that hop count]]
     */
    public function reachableDestinationsByHopCount(string $from): array
    {
        $byHop = [];
        $seen = [];

        foreach ($this->widestPathMatrixByHopCount() as $hop => $matrix) {
            $bucket = [];

            foreach ($matrix[$from] ?? [] as $icao => $weight) {
                if ($weight > 0 && ! isset($seen[$icao])) {
                    $bucket[$icao] = $weight;
                    $seen[$icao] = true;
                }
            }

            $byHop[$hop] = $bucket;
        }

        return $byHop;
    }

    /**
     * Same bounded widest-path search as widestPathMatrix(), but with one
     * node barred from ever being used as an intermediate hop. Used when
     * scoring a candidate flight for a passenger who is already sitting at
     * $exclude: routing back through the airport someone is already at is
     * never a real step forward, even when the graph can technically piece
     * one together, and a mega-hub's edges reappearing after any 1-hop
     * detour is exactly what makes almost anything look "reachable" from
     * one of the hub's own spokes (e.g. a passenger at YMML boarding a
     * flight to YMHB purely because YMHB<->YMML is a strong edge and YMML
     * itself reaches everywhere - a pointless round trip, not progress).
     * Uncached (the excluded node changes per boarding decision) but cheap:
     * this graph is small and the configured hop cap keeps the relaxation bounded.
     *
     * @return array<string, array<string, int>>
     */
    public function widestPathMatrixExcluding(string $exclude): array
    {
        return $this->computeWidestPathMatrix($this->edgeWeights(), $exclude);
    }

    /**
     * The chance a passenger waiting for one leg sees a flight on it before they give up: a leg flown $flights times
     * in the trailing window (CalculateAirportTiers::WINDOW_WEEKS) averages $flights * expiry_days / window days
     * flights in the expiry_days they'll wait, and the chance of at least one is 1 - e^-that. 10 flights in 8 weeks
     * is about 71%, 20 about 92%, 40 about 99%.
     */
    public static function legChance(int $flights): float
    {
        if ($flights <= 0) {
            return 0.0;
        }

        $waitDays = (float) config('passengers.expiry_days');
        $windowDays = CalculateAirportTiers::WINDOW_WEEKS * 7;

        return 1 - exp(-$flights * $waitDays / $windowDays);
    }

    /**
     * How boarding ranks a stop a flight lands at, best first when compared with <=> (bigger wins): fewest flights
     * still needed after it; then, for a stop with a direct route on (one more flight), that direct flight's own
     * chance, with every way on from it only breaking ties; for a stop needing two more, every way on from it.
     * Shared by PassengerBoardingEngine, PassengerOptions and so the viability report, so all three agree.
     *
     * @return array{0: int, 1: float, 2: float}
     */
    public static function stopRank(int $flightsAfter, float $directOnChance, float $everyWayChance): array
    {
        return $flightsAfter === 1
            ? [-1, round($directOnChance, 4), round($everyWayChance, 4)]
            : [-$flightsAfter, round($everyWayChance, 4), 0.0];
    }

    /**
     * Every way on from $stop to $destination within $flightsLeft more flights, for a passenger who has just flown
     * in from $from - and the chance at least one of them gets them there.
     *
     * The ways on: a flight straight there, flown any number of times (boarding takes any flight to a passenger's
     * destination), and - with two or more flights left - each next stop boarding would connect at: busy enough and
     * not international (hop_min_tier), a leg flown at least min_connection_flights times their way, closer to the
     * destination than $stop, not back to $from, and with a way on of its own. A way's chance is its legs' legChance
     * multiplied; the stop's is the chance not every way fails, 1 - (1 - a)(1 - b)..., treating them as independent.
     *
     * A stop only counts as a connection at all (qualifies) if at least one way on clears min_connection_flights on
     * every leg - a direct flight on flown only a few times adds to the chance but never makes a stop worth flying to
     * by itself.
     *
     * @return array{chance: float, qualifies: bool, direct: int, stops: array<int, array{icao: string, leg: int, last_leg: int, chance: float}>}
     */
    public function waysOn(string $stop, string $destination, int $flightsLeft, string $from): array
    {
        return $this->ways["{$stop}|{$destination}|{$flightsLeft}|{$from}"] ??= $this->computeWaysOn($stop, $destination, $flightsLeft, $from);
    }

    /** @return array{chance: float, qualifies: bool, direct: int, stops: array<int, array{icao: string, leg: int, last_leg: int, chance: float}>} */
    private function computeWaysOn(string $stop, string $destination, int $flightsLeft, string $from): array
    {
        $edges = $this->edgeWeights();
        $min = (int) config('passengers.min_connection_flights');
        $direct = (int) ($edges[$stop][$destination] ?? 0);
        $qualifies = $direct >= $min;
        $allFail = 1 - self::legChance($direct);
        $stops = [];

        if ($flightsLeft >= 2) {
            $hopEligible = $this->hopEligibleIcaos();

            foreach ($edges[$stop] ?? [] as $next => $leg) {
                $next = (string) $next;

                if ($next === $from || $next === $stop || $next === $destination || $leg < $min
                    || ! isset($hopEligible[$next]) || $this->isFarther($next, $stop, $destination)) {
                    continue;
                }

                $on = $this->waysOn($next, $destination, $flightsLeft - 1, $stop);

                if (! $on['qualifies']) {
                    continue;
                }

                $chance = self::legChance((int) $leg) * $on['chance'];
                $stops[] = ['icao' => $next, 'leg' => (int) $leg, 'last_leg' => $on['direct'], 'chance' => $chance];
                $allFail *= 1 - $chance;
                $qualifies = true;
            }

            usort($stops, fn (array $a, array $b) => $b['chance'] <=> $a['chance']);
        }

        return ['chance' => $qualifies ? 1 - $allFail : 0.0, 'qualifies' => $qualifies, 'direct' => $direct, 'stops' => $stops];
    }

    /**
     * Whether an airport may serve as an intermediate stop at all - at or
     * above config('passengers.hop_min_tier'), see the class docblock.
     */
    public function isHopEligible(string $icao): bool
    {
        return isset($this->hopEligibleIcaos()[$icao]);
    }

    /**
     * Forces a fresh recompute of both the edge weights and the widest-path
     * matrix, bypassing and repopulating the cache. Cheap at this graph's
     * size (a few hundred airports, sparsely connected) - called at the
     * start of every daily generation run so it never plans against a stale
     * (up to 30-minute-old) view of the network.
     */
    public function refresh(): void
    {
        $this->edgeWeights = $this->computeEdgeWeights();
        $this->ways = [];
        $this->coords = null;
        $this->distances = [];
        $this->hopEligibleIcaos = $this->computeHopEligibleIcaos();
        $this->matrix = $this->computeWidestPathMatrix($this->edgeWeights);
        $this->matrixByHop = $this->computeWidestPathMatrixByHopCount($this->edgeWeights);

        Cache::store(self::CACHE_STORE)->put(self::EDGE_CACHE_KEY, $this->edgeWeights, self::CACHE_TTL_SECONDS);
        Cache::store(self::CACHE_STORE)->put(self::HOP_ELIGIBLE_CACHE_KEY, $this->hopEligibleIcaos, self::CACHE_TTL_SECONDS);
        Cache::store(self::CACHE_STORE)->put(self::MATRIX_CACHE_KEY, $this->matrix, self::CACHE_TTL_SECONDS);
        Cache::store(self::CACHE_STORE)->put(self::HOP_MATRIX_CACHE_KEY, $this->matrixByHop, self::CACHE_TTL_SECONDS);
    }

    /**
     * @return array<string, true> Every airport at or above config('passengers.hop_min_tier') (numerically <=), keyed by icao.
     */
    private function hopEligibleIcaos(): array
    {
        return $this->hopEligibleIcaos ??= Cache::store(self::CACHE_STORE)->remember(
            self::HOP_ELIGIBLE_CACHE_KEY,
            self::CACHE_TTL_SECONDS,
            fn () => $this->computeHopEligibleIcaos()
        );
    }

    /**
     * @return array<string, true>
     */
    private function computeHopEligibleIcaos(): array
    {
        // Never an international airport, whatever tier it has been given: boarding never connects there
        // (PassengerBoardingEngine::assessConnections)
        return Airport::whereNotNull('tier')
            ->where('tier', '<=', config('passengers.hop_min_tier'))
            ->whereNotIn('icao', InternationalDestination::select('icao'))
            ->pluck('icao')
            ->flip()
            ->all();
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function computeEdgeWeights(): array
    {
        $since = Carbon::now()->subWeeks(CalculateAirportTiers::WINDOW_WEEKS);

        // dep/arr are already post-InternationalDestinationRouter values, so
        // the graph automatically only contains VATPAC airports plus curated
        // international hubs - no separate node-universe filtering needed
        // for domestic traffic. A leg touching an international destination
        // is filtered separately below.
        $rows = DB::table('flights')
            ->where('landed_at', '>=', $since)
            ->whereNotNull('dep')
            ->whereNotNull('arr')
            ->whereColumn('dep', '!=', 'arr')
            ->where('dep', '!=', self::UNKNOWN_AERODROME_ICAO)
            ->where('arr', '!=', self::UNKNOWN_AERODROME_ICAO)
            ->select('dep', 'arr', DB::raw('count(*) as cnt'))
            ->groupBy('dep', 'arr')
            ->get();

        $internationalIcaos = InternationalDestination::pluck('icao')->flip()->all();
        $gatewayIcaos = Airport::where('is_international_gateway', true)->pluck('icao')->flip()->all();
        $coords = Airport::select('icao', 'lat', 'lon')->get()->keyBy('icao');
        $minFlightDistanceNm = config('passengers.min_flight_distance_nm');

        $weights = [];

        foreach ($rows as $row) {
            $cnt = (int) $row->cnt;

            // A candidate whose coordinates aren't on record is kept rather
            // than dropped, matching discardCandidatesFartherFromDestination
            // elsewhere - "unknown" isn't evidence the leg is too short.
            $depCoord = $coords->get($row->dep);
            $arrCoord = $coords->get($row->arr);

            // An airport stored with the lat=0/lon=0 "unresolved" sentinel
            // (see RecordVatsimFlights::resolveAirport) is no more a real
            // destination than ZZZZ is - drop it so passengers are never
            // generated toward, or routed via, an airport nobody can locate.
            if ($this->isUnresolved($depCoord) || $this->isUnresolved($arrCoord)) {
                continue;
            }

            if ($depCoord !== null && $arrCoord !== null) {
                $distanceNm = GreatCircle::distanceNm(
                    (float) $depCoord->lat, (float) $depCoord->lon,
                    (float) $arrCoord->lat, (float) $arrCoord->lon
                );

                if ($distanceNm < $minFlightDistanceNm) {
                    continue;
                }
            }

            // A leg touching a curated international destination only
            // enters the graph if its VATPAC side is a flagged
            // international-gateway airport - VATSIM lets anyone file an
            // "international" flight from any strip, which isn't realistic
            // and would otherwise let a tiny regional airport look like a
            // legitimate jumping-off point for an overseas itinerary. A
            // leg between two international destinations (no VATPAC side
            // at all) is untouched by this rule.
            $depIsIntl = isset($internationalIcaos[$row->dep]);
            $arrIsIntl = isset($internationalIcaos[$row->arr]);

            if ($depIsIntl !== $arrIsIntl) {
                $vatpacSide = $depIsIntl ? $row->arr : $row->dep;

                if (! isset($gatewayIcaos[$vatpacSide])) {
                    continue;
                }
            }

            // Counted the way it was flown only. An A->B flight used to count
            // for B->A as well, so a passenger could be sent along a leg
            // nobody ever flies their way, and wait for a flight that never
            // comes. A quiet airport nobody flies out of is now a dead end,
            // which is what it is.
            $weights[$row->dep][$row->arr] = ($weights[$row->dep][$row->arr] ?? 0) + $cnt;
        }

        return $weights;
    }

    private function isUnresolved(?Airport $coord): bool
    {
        return $coord !== null && (float) $coord->lat === 0.0 && (float) $coord->lon === 0.0;
    }

    /**
     * Bounded-relaxation widest path: rather than summing edge weights and
     * keeping the minimum-cost path, this keeps the maximum, over every path
     * of at most config('passengers.max_hops') edges, of the minimum edge weight along that path.
     * A direct edge is itself a 1-hop path. Built by repeatedly calling
     * extendByOneHop - see its docblock for how a single relaxation step
     * works.
     *
     * $excludeMid, when given, is never used as an intermediate hop (see
     * widestPathMatrixExcluding) - it can still appear as a path's starting
     * node or as a destination, just never as a waypoint in between.
     * $maxHops overrides config('passengers.max_hops') (see
     * waysOn).
     *
     * @param  array<string, array<string, int>>  $edges
     * @return array<string, array<string, int>>
     */
    private function computeWidestPathMatrix(array $edges, ?string $excludeMid = null, ?int $maxHops = null): array
    {
        $dist = $edges;
        $hopEligible = $this->hopEligibleIcaos();

        for ($hop = 2; $hop <= ($maxHops ?? config('passengers.max_hops')); $hop++) {
            $dist = $this->extendByOneHop($dist, $edges, $hopEligible, $excludeMid);
        }

        return $dist;
    }

    /**
     * Same bounded-relaxation search as computeWidestPathMatrix, but
     * returning every intermediate step instead of only the final one - see
     * reachableDestinationsByHopCount for why GeneratePassengerItineraries
     * needs the by-hop-count breakdown rather than just the merged result.
     *
     * @param  array<string, array<string, int>>  $edges
     * @return array<int, array<string, array<string, int>>>
     */
    private function computeWidestPathMatrixByHopCount(array $edges): array
    {
        // Direct itineraries: only along a route flown at least min_direct_flights times - one or two flights in
        // 8 weeks almost never turns up again before the passenger gives up (expiry_days).
        $minDirect = config('passengers.min_direct_flights');
        $direct = [];

        foreach ($edges as $from => $row) {
            foreach ($row as $to => $flights) {
                if ($flights >= $minDirect) {
                    $direct[$from][$to] = $flights;
                }
            }
        }

        // Connecting itineraries: paths of exactly that many legs, every leg a real connection (see
        // extendByOneHop), built separately so a thin direct route never sneaks back in as a "connection".
        $hopEligible = $this->hopEligibleIcaos();
        $exact = $edges;
        $byHop = [1 => $direct];

        for ($hop = 2; $hop <= config('passengers.max_hops'); $hop++) {
            $exact = $this->extendByOneHop($exact, $edges, $hopEligible, carry: false);
            $cumulative = $byHop[$hop - 1];

            foreach ($exact as $from => $row) {
                foreach ($row as $to => $weight) {
                    $cumulative[$from][$to] = max($cumulative[$from][$to] ?? 0, $weight);
                }
            }

            $byHop[$hop] = $cumulative;
        }

        return $byHop;
    }

    /**
     * One relaxation step of the bounded widest-path search: puts one more leg in FRONT of every path in $dist
     * (built from at most N-1 edges), returning the widest-path matrix for at most N edges - carrying forward
     * shorter paths unchanged (extending is never forced) is what keeps a direct or short connection from being
     * displaced by a longer one that happens to still qualify.
     *
     * Paths grow from the destination end, i -> stop + (stop -> ... -> j), so every stop is checked against the
     * final destination j, exactly as boarding checks it at each airport along the way
     * (PassengerBoardingEngine::decideGroup): each stop must be closer to j than the airport before it. Growing
     * from the other end would only ever compare against the end of the path so far.
     *
     * $hopEligible restricts which airports may ever be a stop - one below config('passengers.hop_min_tier') never
     * counts as a real connecting point (see class docblock), though it remains valid as a path's start or final
     * destination. $excludeMid is never a stop either (see waysOn).
     *
     * Both the leg added ($iToStop) and the path it joins ($stopToJ) must clear
     * config('passengers.min_connection_flights'). $stopToJ is a widest-path value, the weakest leg on that path,
     * so checking it covers every later leg at once, including its last, which stops being a direct flight the
     * moment a leg is put in front of it.
     *
     * @param  array<string, array<string, int>>  $dist
     * @param  array<string, array<string, int>>  $edges
     * @param  array<string, true>  $hopEligible
     * @return array<string, array<string, int>>
     */
    private function extendByOneHop(array $dist, array $edges, array $hopEligible, ?string $excludeMid = null, bool $carry = true): array
    {
        // Without $carry, only paths exactly one leg longer than $dist's
        $next = $carry ? $dist : [];
        $minConnectionFlights = config('passengers.min_connection_flights');

        foreach ($edges as $i => $outEdges) {
            foreach ($outEdges as $stop => $iToStop) {
                if ($stop === $i || $stop === $excludeMid || $iToStop < $minConnectionFlights || ! isset($hopEligible[$stop])) {
                    continue;
                }

                foreach ($dist[$stop] ?? [] as $j => $stopToJ) {
                    if ($j === $i || $j === $stop || $stopToJ < $minConnectionFlights) {
                        continue;
                    }

                    // A stop must be closer to where they're going than where they are, as boarding requires -
                    // otherwise the route exists here but is never flown
                    if ($this->isFarther($stop, $i, $j)) {
                        continue;
                    }

                    $candidate = min($iToStop, $stopToJ);

                    if ($candidate > ($next[$i][$j] ?? 0)) {
                        $next[$i][$j] = $candidate;
                    }
                }
            }
        }

        return $next;
    }

    /** Whether $stop is no closer to $to than $from is. Unknown coordinates aren't evidence of being farther. */
    private function isFarther(string $stop, string $from, string $to): bool
    {
        $stopDistance = $this->distanceNm($stop, $to);
        $fromDistance = $this->distanceNm($from, $to);

        return $stopDistance !== null && $fromDistance !== null && $stopDistance >= $fromDistance;
    }

    private function distanceNm(string $a, string $b): ?float
    {
        $key = "{$a}|{$b}";

        if (array_key_exists($key, $this->distances)) {
            return $this->distances[$key];
        }

        $this->coords ??= Airport::whereNotNull('lat')->whereNotNull('lon')->get(['icao', 'lat', 'lon'])
            ->mapWithKeys(fn (Airport $airport) => [$airport->icao => [(float) $airport->lat, (float) $airport->lon]])
            ->all();

        $from = $this->coords[$a] ?? null;
        $to = $this->coords[$b] ?? null;

        return $this->distances[$key] = $from === null || $to === null
            ? null
            : GreatCircle::distanceNm($from[0], $from[1], $to[0], $to[1]);
    }
}
