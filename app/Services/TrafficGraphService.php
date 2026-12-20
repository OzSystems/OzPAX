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
 * The directed traffic graph (flights flown A->B over the last CalculateAirportTiers::WINDOW_WEEKS) and route
 * plausibility over it, shared by itinerary generation and boarding so both agree.
 *
 * A route's strength is its widest path: the best path's weakest leg. Paths are at most passengers.max_hops legs.
 * Stops must be at or above passengers.hop_min_tier, not international, and closer to the destination each time;
 * every leg of a connecting path needs passengers.min_connection_flights. Legs shorter than
 * passengers.min_flight_distance_nm are ignored, and a leg to or from an international destination counts only from
 * an international gateway.
 */
class TrafficGraphService
{
    private const CACHE_TTL_SECONDS = 1800;

    // On disk: the matrices outgrow a database cache row (MySQL max_allowed_packet)
    private const CACHE_STORE = 'file';

    // The flight-plan placeholder for an unlisted aerodrome: never a graph node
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

    /** @var array<string, array<string, mixed>> waysOn results, by stop, destination and flights left - before leaving out where from */
    private array $ways = [];

    /** @var array<string, array{0: float, 1: float}>|null Airport coordinates, for the closer-to-destination rule */
    private ?array $coords = null;

    /** @var array<string, float> Great-circle distances already worked out, keyed "A|B" */
    private array $distances = [];

    /**
     * Flights flown each way over the window: A->B counts only flights from A to B.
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
     * @return array<int, array<string, array<string, int>>> [hopCount => matrix], cumulative: matrix[2] includes matrix[1].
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
     * Every icao reachable from $from, bucketed by the fewest flights needed, not by score - so generation can aim
     * for passengers.hop_distribution.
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
     * The widest-path matrix with $exclude never a stop: routing back through the airport a passenger is already at
     * is never progress. Uncached, as $exclude changes per decision.
     *
     * @return array<string, array<string, int>>
     */
    public function widestPathMatrixExcluding(string $exclude): array
    {
        return $this->computeWidestPathMatrix($this->edgeWeights(), $exclude);
    }

    /**
     * The chance of at least one flight on a leg before a waiting passenger gives up: a leg flown $flights times in
     * the window averages $flights * expiry_days / window days flights in that time, so 1 - e^-that. 10 flights in 8
     * weeks is about 71%, 20 about 92%, 40 about 99%.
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
     * How a stop ranks, bigger wins with <=>: fewest flights still needed; then, with one more flight to go, that
     * direct flight's chance (every way on only breaks ties); with two more, every way on. Shared by boarding,
     * PassengerOptions and the viability report.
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
     * Every way on from $stop to $destination within $flightsLeft flights, for a passenger just in from $from, and the
     * chance at least one works: 1 - (1 - a)(1 - b)..., each way's chance its legs' legChance multiplied.
     *
     * The ways: a direct flight (any count), and with two or more flights left, each next stop boarding would use
     * (eligible, leg >= min_connection_flights, closer, not back to $from, with a way on of its own). The stop
     * qualifies only if some way clears min_connection_flights on every leg.
     *
     * @return array{chance: float, qualifies: bool, direct: int, stops: array<int, array{icao: string, leg: int, last_leg: int, chance: float}>}
     */
    public function waysOn(string $stop, string $destination, int $flightsLeft, string $from): array
    {
        // Kept without $from, so the cache doesn't grow with every airport a passenger could come from (the
        // viability report asks for thousands of trips). Leaving $from out afterwards gives the same answer: each way
        // on through a next stop is worked out from that stop, never from $from.
        $ways = $this->ways["{$stop}|{$destination}|{$flightsLeft}"] ??= $this->computeWaysOn($stop, $destination, $flightsLeft);

        if (! in_array($from, array_column($ways['stops'], 'icao'), true)) {
            return $ways;
        }

        $stops = array_values(array_filter($ways['stops'], fn (array $next) => $next['icao'] !== $from));
        $qualifies = $ways['direct'] >= (int) config('passengers.min_connection_flights') || $stops !== [];
        $allFail = 1 - self::legChance($ways['direct']);

        foreach ($stops as $next) {
            $allFail *= 1 - $next['chance'];
        }

        return ['chance' => $qualifies ? 1 - $allFail : 0.0, 'qualifies' => $qualifies, 'direct' => $ways['direct'], 'stops' => $stops];
    }

    /** @return array{chance: float, qualifies: bool, direct: int, stops: array<int, array{icao: string, leg: int, last_leg: int, chance: float}>} */
    private function computeWaysOn(string $stop, string $destination, int $flightsLeft): array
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

                if ($next === $stop || $next === $destination || $leg < $min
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

    /** Whether an airport may be a stop at all (passengers.hop_min_tier, never international). */
    public function isHopEligible(string $icao): bool
    {
        return isset($this->hopEligibleIcaos()[$icao]);
    }

    /** Recomputes everything and refills the cache - at the start of each generation run. */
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
        // Never an international airport, whatever its tier: boarding never connects there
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

        // dep/arr are already rerouted, so the nodes are VATPAC airports and international destinations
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

            // Unknown coordinates are kept; an airport nobody could place (0, 0) is dropped
            $depCoord = $coords->get($row->dep);
            $arrCoord = $coords->get($row->arr);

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

            // A leg to or from an international destination counts only from an international gateway: anyone can
            // file overseas from any strip
            $depIsIntl = isset($internationalIcaos[$row->dep]);
            $arrIsIntl = isset($internationalIcaos[$row->arr]);

            if ($depIsIntl !== $arrIsIntl) {
                $vatpacSide = $depIsIntl ? $row->arr : $row->dep;

                if (! isset($gatewayIcaos[$vatpacSide])) {
                    continue;
                }
            }

            $weights[$row->dep][$row->arr] = ($weights[$row->dep][$row->arr] ?? 0) + $cnt;
        }

        return $weights;
    }

    private function isUnresolved(?Airport $coord): bool
    {
        return $coord !== null && (float) $coord->lat === 0.0 && (float) $coord->lon === 0.0;
    }

    /**
     * Widest path over every path of at most max_hops legs ($maxHops overrides it). $excludeMid is never a stop.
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
     * The widest-path matrix at each hop count, for reachableDestinationsByHopCount.
     *
     * @param  array<string, array<string, int>>  $edges
     * @return array<int, array<string, array<string, int>>>
     */
    private function computeWidestPathMatrixByHopCount(array $edges): array
    {
        // Direct itineraries need min_direct_flights: a route flown once or twice rarely comes round again in time
        $minDirect = config('passengers.min_direct_flights');
        $direct = [];

        foreach ($edges as $from => $row) {
            foreach ($row as $to => $flights) {
                if ($flights >= $minDirect) {
                    $direct[$from][$to] = $flights;
                }
            }
        }

        // Connecting ones: exactly that many legs, so a thin direct route never comes back as a "connection"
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
     * One step of the widest-path search: puts a leg in front of every path in $dist, i -> stop + (stop -> ... -> j),
     * so each stop is checked against the final destination j, as boarding checks it. With $carry, shorter paths are
     * kept as they are.
     *
     * Both the new leg and the path it joins need min_connection_flights; the path's value is its weakest leg, so that
     * covers every later leg too.
     *
     * @param  array<string, array<string, int>>  $dist
     * @param  array<string, array<string, int>>  $edges
     * @param  array<string, true>  $hopEligible
     * @return array<string, array<string, int>>
     */
    private function extendByOneHop(array $dist, array $edges, array $hopEligible, ?string $excludeMid = null, bool $carry = true): array
    {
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

                    // Each stop closer to the destination, as boarding requires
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
