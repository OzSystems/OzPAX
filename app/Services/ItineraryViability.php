<?php

namespace App\Services;

use App\Models\Airport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Checks every itinerary under way (waiting or boarded) against today's rules - the same ones PassengerOptions
 * shows for one passenger and the boarding engine boards by - and reports how many can still get where they're
 * going, and why the rest can't. For the console's viability report.
 *
 * Each passenger gets one verdict:
 *
 * - viable: a direct route flown at least min_direct_flights times their way, or a connection that passes every
 *   rule, or (boarded) the flight they're on lands at their destination.
 * - at_risk: only a direct route flown a few times their way. Boarding would take them if one turns up, but the
 *   generator no longer makes trips like this, as one rarely turns up before they expire.
 * - not_viable: nothing flown their way to their destination, and no stop that passes the rules.
 *
 * Passengers are grouped by where they are, where they're going and how many flights they've taken, so each trip
 * is only assessed once however many passengers share it.
 */
class ItineraryViability
{
    /** A trip that fails this soon after being generated was made under rules the generator no longer has. */
    public const RECENT_HOURS = 2;

    public const REASONS = [
        'direct' => 'Can fly straight there',
        'connection' => 'Can get there with one stop',
        'two_stops' => 'Can get there with two stops',
        'final_flight' => 'On board the flight to their destination',
        'thin_direct' => 'Straight route, but rarely flown',
        'out_of_flights' => 'Used their flights, none straight on',
        'tier1_no_direct' => 'Tier 1 to Tier 1, nobody flies it',
        'no_route' => 'No way to get there',
        'no_flight' => 'Boarded a flight that’s gone',
    ];

    /**
     * What each reason means, in full, with today's numbers.
     */
    public static function explain(string $reason): string
    {
        $minDirect = (int) config('passengers.min_direct_flights');
        $minLeg = (int) config('passengers.min_connection_flights');
        $hopTier = (int) config('passengers.hop_min_tier');
        $maxHops = (int) config('passengers.max_hops');

        return match ($reason) {
            'direct' => "Pilots have flown from where they are straight to their destination at least {$minDirect} times in 8 weeks, so a flight that takes them all the way is likely to turn up. Includes boarded passengers whose flight lands somewhere with a route like that on.",
            'connection' => "Nothing busy enough flies straight there, but there's a stop with a direct route on: both legs flown at least {$minLeg} times their way in 8 weeks, the stop Tier {$hopTier} or busier, not international, closer to their destination than they are now, and likelier to get them there than waiting for a direct flight - counting every way on from the stop.",
            'two_stops' => "No stop has a direct route on, but one leads to a second stop that does: three flights, every leg flown at least {$minLeg} times their way in 8 weeks, each stop Tier {$hopTier} or busier, not international, and closer to their destination than the airport before it. Boarding still takes a one-stop route if one turns up.",
            'final_flight' => 'Boarded on a flight that lands at their destination: their trip ends when it does.',
            'thin_direct' => 'The only way there is straight, and pilots have flown it only 1 to '.($minDirect - 1).' times their way in 8 weeks, so they may give up waiting before one turns up.',
            'out_of_flights' => 'Taken '.($maxHops - 1)." of their {$maxHops} flights, so only a flight straight to their destination will do, and nobody has flown that way in 8 weeks.",
            'tier1_no_direct' => 'Both ends are Tier 1, where passengers only fly direct, and nobody has flown it their way in 8 weeks.',
            'no_route' => 'Nobody has flown straight there their way in 8 weeks, and every stop they could fly to is ruled out (see “Stops from here” below for why).',
            'no_flight' => 'Marked boarded on a flight session that no longer exists. The hourly stranding check returns them to where they started.',
            default => '',
        };
    }

    public const VERDICTS = ['viable', 'at_risk', 'not_viable'];

    /** The countdown's top routes are shown for this many days left (under 1, 1-2, 2-3): later ones have time. */
    public const COUNTDOWN_ROUTE_DAYS = 3;

    public const COUNTDOWN_TOP_ROUTES = 3;

    /** Chance-of-getting-there bands for the report, lowest bound first-matched from the top. */
    public const CHANCE_BANDS = ['90' => '90% or more', '70' => '70–90%', '40' => '40–70%', '0' => 'Under 40%'];

    public function __construct(
        private readonly PassengerOptions $options,
        private readonly TrafficGraphService $graph,
    ) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $now = Carbon::now();
        $recentSince = $now->copy()->subHours(self::RECENT_HOURS);
        $minDirect = (int) config('passengers.min_direct_flights');
        $airports = Airport::get(['icao', 'name', 'lat', 'lon', 'tier'])->keyBy('icao');

        $countdownDays = self::countdownDays();
        $trips = $this->trips($recentSince, $now, $countdownDays);
        $countdown = array_fill_keys(array_keys($countdownDays), array_fill_keys(self::VERDICTS, 0));
        $countdownRoutes = array_fill(0, min(self::COUNTDOWN_ROUTE_DAYS, count($countdownDays) - 1), array_fill_keys(self::VERDICTS, []));
        $verdicts = array_fill_keys(self::VERDICTS, 0);
        $reasons = array_fill_keys(array_keys(self::REASONS), 0);
        $byStatus = [];
        $failingPairs = [];
        $failingAirports = [];
        $ruledOutTotals = [];
        $recentFailures = 0;
        $generatorDisagrees = 0;
        $generatorDisagreesRecent = 0;
        $newestFailure = null;
        $reachable = [];
        $routes = ['connection' => [], 'two_stops' => []];
        $bands = array_fill_keys(array_keys(self::CHANCE_BANDS), 0);
        $chanceSum = 0.0;
        $chanceByReason = [];

        foreach ($trips as $trip) {
            [$verdict, $reason, $assessment] = $this->judge($trip, $airports, $minDirect);
            $count = (int) $trip->passengers;

            $verdicts[$verdict] += $count;
            $reasons[$reason] += $count;
            $byStatus[$trip->status][$verdict] = ($byStatus[$trip->status][$verdict] ?? 0) + $count;

            foreach (array_keys($countdownDays) as $bucket) {
                $left = (int) $trip->{"left_{$bucket}"};
                $countdown[$bucket][$verdict] += $left;

                if ($left > 0 && isset($countdownRoutes[$bucket])) {
                    $route = "{$trip->current_icao}>{$trip->destination_icao}";
                    $countdownRoutes[$bucket][$verdict][$route] = ($countdownRoutes[$bucket][$verdict][$route] ?? 0) + $left;
                }
            }

            $chance = $this->tripChance($reason, $assessment);
            $chanceSum += $chance * $count;
            $chanceByReason[$reason] = ($chanceByReason[$reason] ?? 0) + $chance * $count;
            $band = (string) collect(array_keys(self::CHANCE_BANDS))->first(fn ($floor) => $chance >= (int) $floor);
            $bands[$band] += $count;

            if (isset($routes[$reason])) {
                $this->addRoute($routes[$reason], $reason, $trip, $assessment, $count);
            }

            if ($verdict === 'viable') {
                continue;
            }

            if ($verdict === 'not_viable') {
                $recentFailures += (int) $trip->recent;
                $newestFailure = max($newestFailure, $trip->newest);
            }

            // Would the generator make this trip from here today? Only asked of trips still at their start.
            if ($trip->status === 'waiting' && (int) $trip->legs === 0) {
                $reachable[$trip->current_icao] ??= $this->reachableFrom($trip->current_icao);

                if (! isset($reachable[$trip->current_icao][$trip->destination_icao])) {
                    $generatorDisagrees += $count;
                    $generatorDisagreesRecent += (int) $trip->recent;
                }
            }

            $from = $trip->status === 'boarded' ? ($trip->flight_arr ?? $trip->current_icao) : $trip->current_icao;
            $key = "{$from}>{$trip->destination_icao}>{$reason}";
            $failingPairs[$key] ??= [
                'from' => $from,
                'destination' => $trip->destination_icao,
                'verdict' => $verdict,
                'reason' => $reason,
                'passengers' => 0,
                'recent' => 0,
                'newest' => null,
                'sample_id' => (int) $trip->sample_id,
                'direct' => $assessment['direct']['flights'] ?? 0,
                'other_way' => $assessment['direct']['other_way'] ?? 0,
                'ruled_out' => $assessment['ruled_out'] ?? [],
                'stops_from_here' => array_sum($assessment['ruled_out'] ?? []),
            ];
            $failingPairs[$key]['passengers'] += $count;
            $failingPairs[$key]['recent'] += (int) $trip->recent;
            $failingPairs[$key]['newest'] = max($failingPairs[$key]['newest'], $trip->newest);

            $failingAirports[$from] = ($failingAirports[$from] ?? 0) + $count;

            foreach ($assessment['ruled_out'] ?? [] as $why => $stops) {
                $ruledOutTotals[$why] = ($ruledOutTotals[$why] ?? 0) + $count;
            }
        }

        $total = array_sum($verdicts);
        $averageByReason = [];

        foreach ($chanceByReason as $reason => $sum) {
            $averageByReason[$reason] = round($sum / max(1, $reasons[$reason]), 1);
        }
        uasort($failingPairs, fn (array $a, array $b) => $b['passengers'] <=> $a['passengers']);
        arsort($failingAirports);
        arsort($ruledOutTotals);

        foreach ($routes as $kind => $list) {
            uasort($list, fn (array $a, array $b) => $b['passengers'] <=> $a['passengers']);
            $passengers = array_sum(array_column($list, 'passengers'));
            $routes[$kind] = [
                'trips' => count($list),
                'passengers' => $passengers,
                // Of each trip's best route, weighted by its passengers
                'average_chance' => $passengers > 0
                    ? round(array_sum(array_map(fn (array $r) => $r['chance'] * $r['passengers'], $list)) / $passengers, 1)
                    : null,
                'top' => array_slice(array_values($list), 0, 25),
            ];
        }

        return [
            'generated_at' => $now,
            'total' => $total,
            'trips' => $trips->count(),
            'verdicts' => $verdicts,
            'share' => array_map(fn (int $n) => $total > 0 ? round($n / $total * 100, 1) : 0.0, $verdicts),
            'reasons' => array_filter($reasons),
            'by_status' => $byStatus,
            'countdown' => $countdown,
            'countdown_labels' => $countdownDays,
            'countdown_routes' => array_map(fn (array $byVerdict) => array_map(function (array $routes) {
                arsort($routes);

                return collect(array_slice($routes, 0, self::COUNTDOWN_TOP_ROUTES, true))->map(function (int $n, string $route) {
                    [$from, $destination] = explode('>', $route);

                    return ['from' => $from, 'destination' => $destination, 'passengers' => $n];
                })->values()->all();
            }, $byVerdict), $countdownRoutes),
            'failing_pairs' => array_slice(array_values($failingPairs), 0, 40),
            'failing_airports' => collect(array_slice($failingAirports, 0, 15, true))
                ->map(fn (int $n, string $icao) => ['icao' => $icao, 'passengers' => $n, 'tier' => $airports->get($icao)?->tier, 'name' => $airports->get($icao)?->name])
                ->values()->all(),
            'ruled_out' => $ruledOutTotals,
            'routes' => $routes,
            'average_chance' => $total > 0 ? round($chanceSum / $total, 1) : null,
            'chance_bands' => $bands,
            'chance_by_reason' => $averageByReason,
            'recent_hours' => self::RECENT_HOURS,
            'recent_failures' => $recentFailures,
            'newest_failure' => $newestFailure ? Carbon::parse($newestFailure) : null,
            'generator_disagrees' => $generatorDisagrees,
            'generator_disagrees_recent' => $generatorDisagreesRecent,
            'rules' => [
                'max_hops' => (int) config('passengers.max_hops'),
                'min_direct_flights' => $minDirect,
                'min_connection_flights' => (int) config('passengers.min_connection_flights'),
                'hop_min_tier' => (int) config('passengers.hop_min_tier'),
                'direct_flight_threshold' => (int) config('passengers.direct_flight_threshold'),
            ],
        ];
    }

    /**
     * Every itinerary under way, grouped into trips: status, where they are (or, boarded, where their flight
     * lands), destination and flights taken.
     *
     * @param  array<int|string, string>  $countdownDays  from countdownDays()
     * @return Collection<int, object>
     */
    private function trips(Carbon $recentSince, Carbon $now, array $countdownDays): Collection
    {
        $legs = DB::table('passenger_flight_history')
            ->select('passenger_id', DB::raw('count(*) as legs'))
            ->groupBy('passenger_id');

        $query = DB::table('passengers as p')
            ->leftJoinSub($legs, 'h', 'h.passenger_id', '=', 'p.id')
            ->leftJoin('flight_sessions as s', 's.id', '=', 'p.boarded_flight_session_id')
            ->whereIn('p.status', ['waiting', 'boarded'])
            // Event passengers (GenerateEventPassengers) fly event routes, which need no history
            ->whereNull('p.vatsim_event_id')
            ->groupBy('p.status', 'p.current_icao', 'p.destination_icao', 's.arr', DB::raw('coalesce(h.legs, 0)'))
            ->select('p.status', 'p.current_icao', 'p.destination_icao', 's.arr as flight_arr')
            ->selectRaw('coalesce(h.legs, 0) as legs')
            ->selectRaw('count(*) as passengers')
            ->selectRaw('max(p.generated_at) as newest')
            ->selectRaw('min(p.id) as sample_id')
            ->selectRaw('sum(case when p.generated_at >= ? then 1 else 0 end) as recent', [$recentSince]);

        // Waiting passengers by whole days left before ExpireStrandedPassengers strands them (boarded ones get a
        // fresh expiry when they land). The last day is open-ended, in case expiry_days was made shorter.
        foreach (array_keys($countdownDays) as $bucket) {
            [$after, $until] = self::countdownRange($bucket, $now);
            $sql = implode(' and ', array_filter([$after ? 'p.expires_at > ?' : null, $until ? 'p.expires_at <= ?' : null]));
            $query->selectRaw("sum(case when p.status = 'waiting' and {$sql} then 1 else 0 end) as left_{$bucket}", array_values(array_filter([$after, $until])));
        }

        return $query->get();
    }

    /**
     * The expires_at range of a countdown bucket: after (exclusive) and until (inclusive), null for open-ended.
     * The last day is open-ended, in case expiry_days was made shorter.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function countdownRange(int|string $bucket, Carbon $now): array
    {
        $last = array_key_last(self::countdownDays());

        return match (true) {
            $bucket === 'overdue' => [null, $now->copy()],
            $bucket === $last => [$now->copy()->addDays($bucket), null],
            default => [$now->copy()->addDays($bucket), $now->copy()->addDays($bucket + 1)],
        };
    }

    /** @return array<int|string, string> Each countdown bucket's label: 'overdue', then whole days left, 0 first. */
    public static function countdownDays(): array
    {
        $days = max(1, (int) config('passengers.expiry_days'));
        $labels = ['overdue' => 'Due at the next hourly check'];

        for ($day = 0; $day < $days; $day++) {
            $labels[$day] = match (true) {
                $day === 0 => 'Under 1 day',
                $day === $days - 1 => "{$day}+ days",
                default => "{$day}–".($day + 1).' days',
            };
        }

        return $labels;
    }

    /**
     * @param  Collection<string, Airport>  $airports
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function judge(object $trip, Collection $airports, int $minDirect): array
    {
        $legs = (int) $trip->legs;
        $from = $trip->current_icao;

        if ($trip->status === 'boarded') {
            if ($trip->flight_arr === null) {
                return ['not_viable', 'no_flight', []];
            }

            if ($trip->flight_arr === $trip->destination_icao) {
                return ['viable', 'final_flight', []];
            }

            // Judged from where the flight lands, with the flight they're on counted
            $from = $trip->flight_arr;
            $legs++;
        }

        $assessment = $this->options->assess($from, $trip->destination_icao, $legs, $airports);
        $direct = $assessment['direct']['flights'];

        return match (true) {
            $direct >= $minDirect => ['viable', 'direct', $assessment],
            collect($assessment['vias'])->contains('direct_onward', true) => ['viable', 'connection', $assessment],
            $assessment['vias'] !== [] => ['viable', 'two_stops', $assessment],
            $direct > 0 => ['at_risk', 'thin_direct', $assessment],
            $assessment['hops_left'] < 1 => ['not_viable', 'out_of_flights', $assessment],
            $assessment['connections_blocked'] !== null => ['not_viable', 'tier1_no_direct', $assessment],
            default => ['not_viable', 'no_route', $assessment],
        };
    }

    /**
     * Adds a trip that can get there with one stop or two to its section of the report: the route boarding would take
     * first, its chance counting every way on from the stop, and how many routes it has in all.
     *
     * @param  array<string, array<string, mixed>>  $list
     * @param  array<string, mixed>  $assessment
     */
    private function addRoute(array &$list, string $kind, object $trip, array $assessment, int $count): void
    {
        $from = $assessment['current'];
        $destination = $assessment['destination'];
        $best = null;
        $options = 0;

        // The stop boarding would pick first (PassengerOptions orders them as boarding ranks them), with its chance
        // counting every way on from it, shown by its likeliest way on
        foreach ($assessment['vias'] as $via) {
            $options += ($via['direct_on'] !== null ? 1 : 0) + count($via['then']);

            if ($best !== null || ($kind === 'connection') !== $via['direct_onward']) {
                continue;
            }

            $then = $via['then'][0] ?? null;
            $best = $via['direct_onward'] || $then === null
                ? ['route' => [$from, $via['icao'], $destination], 'legs' => [$via['first_leg'], $via['second_leg']]]
                : ['route' => [$from, $via['icao'], $then['icao'], $destination], 'legs' => [$via['first_leg'], $then['leg'], $then['last_leg']]];
            $best['chance'] = $via['chance'];
            // Every way on from the stop, each with its own chance from where the passenger is
            $best['ways'] = array_merge(
                $via['direct_on'] !== null ? [['route' => "straight to {$destination}", 'flights' => [$via['direct_on']['flights']], 'chance' => $via['direct_on']['chance'], 'weak' => ! $via['direct_onward']]] : [],
                array_map(fn (array $then) => ['route' => "via {$then['icao']}", 'flights' => [$then['leg'], $then['last_leg']], 'chance' => $then['chance'], 'weak' => false], $via['then']),
            );
        }

        if ($best === null) {
            return;
        }

        $key = "{$from}>{$destination}";
        $list[$key] ??= $best + ['from' => $from, 'destination' => $destination, 'passengers' => 0, 'boarded' => 0, 'options' => $options, 'sample_id' => (int) $trip->sample_id];
        $list[$key]['passengers'] += $count;

        if ($trip->status === 'boarded') {
            $list[$key]['boarded'] += $count;
        }
    }

    /**
     * A trip's chance of getting there, in %, counting every way: waiting for a direct flight and flying to any of
     * its stops (each counting every way on from it), treating them as independent - 1 - (1 - a)(1 - b)...
     *
     * @param  array<string, mixed>  $assessment
     */
    private function tripChance(string $reason, array $assessment): float
    {
        if ($reason === 'final_flight') {
            return 100.0;
        }

        if (($assessment['direct'] ?? null) === null) {
            return 0.0;
        }

        $allFail = 1 - $assessment['direct']['chance'] / 100;

        foreach ($assessment['vias'] as $via) {
            $allFail *= 1 - $via['chance'] / 100;
        }

        return round((1 - $allFail) * 100, 1);
    }

    /** @return array<string, true> Every destination the generator could pick from $icao today, in any hop bucket. */
    private function reachableFrom(string $icao): array
    {
        $reachable = [];

        foreach ($this->graph->reachableDestinationsByHopCount($icao) as $bucket) {
            $reachable += array_fill_keys(array_keys($bucket), true);
        }

        return $reachable;
    }
}
