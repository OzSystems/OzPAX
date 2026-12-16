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
        'direct' => 'Direct route flown their way',
        'connection' => 'A connection that passes every rule',
        'final_flight' => 'On the flight to their destination',
        'thin_direct' => 'Only a thin direct route (fewer than the direct minimum their way)',
        'out_of_flights' => 'Out of flights, and nothing flown direct their way',
        'tier1_no_direct' => 'Tier 1 to Tier 1, holding for a direct flight nobody flies their way',
        'no_route' => 'Nothing flown their way, and no stop passes the rules',
        'no_flight' => 'Boarded on a flight that no longer exists',
    ];

    public const VERDICTS = ['viable', 'at_risk', 'not_viable'];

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

        $trips = $this->trips($recentSince);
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

        foreach ($trips as $trip) {
            [$verdict, $reason, $assessment] = $this->judge($trip, $airports, $minDirect);
            $count = (int) $trip->passengers;

            $verdicts[$verdict] += $count;
            $reasons[$reason] += $count;
            $byStatus[$trip->status][$verdict] = ($byStatus[$trip->status][$verdict] ?? 0) + $count;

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
        uasort($failingPairs, fn (array $a, array $b) => $b['passengers'] <=> $a['passengers']);
        arsort($failingAirports);
        arsort($ruledOutTotals);

        return [
            'generated_at' => $now,
            'total' => $total,
            'trips' => $trips->count(),
            'verdicts' => $verdicts,
            'share' => array_map(fn (int $n) => $total > 0 ? round($n / $total * 100, 1) : 0.0, $verdicts),
            'reasons' => array_filter($reasons),
            'by_status' => $byStatus,
            'failing_pairs' => array_slice(array_values($failingPairs), 0, 40),
            'failing_airports' => collect(array_slice($failingAirports, 0, 15, true))
                ->map(fn (int $n, string $icao) => ['icao' => $icao, 'passengers' => $n, 'tier' => $airports->get($icao)?->tier, 'name' => $airports->get($icao)?->name])
                ->values()->all(),
            'ruled_out' => $ruledOutTotals,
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
     * @return Collection<int, object>
     */
    private function trips(Carbon $recentSince): Collection
    {
        $legs = DB::table('passenger_flight_history')
            ->select('passenger_id', DB::raw('count(*) as legs'))
            ->groupBy('passenger_id');

        return DB::table('passengers as p')
            ->leftJoinSub($legs, 'h', 'h.passenger_id', '=', 'p.id')
            ->leftJoin('flight_sessions as s', 's.id', '=', 'p.boarded_flight_session_id')
            ->whereIn('p.status', ['waiting', 'boarded'])
            ->groupBy('p.status', 'p.current_icao', 'p.destination_icao', 's.arr', DB::raw('coalesce(h.legs, 0)'))
            ->select('p.status', 'p.current_icao', 'p.destination_icao', 's.arr as flight_arr')
            ->selectRaw('coalesce(h.legs, 0) as legs')
            ->selectRaw('count(*) as passengers')
            ->selectRaw('max(p.generated_at) as newest')
            ->selectRaw('min(p.id) as sample_id')
            ->selectRaw('sum(case when p.generated_at >= ? then 1 else 0 end) as recent', [$recentSince])
            ->get();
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
            $assessment['vias'] !== [] => ['viable', 'connection', $assessment],
            $direct > 0 => ['at_risk', 'thin_direct', $assessment],
            $assessment['hops_left'] < 1 => ['not_viable', 'out_of_flights', $assessment],
            $assessment['connections_blocked'] !== null => ['not_viable', 'tier1_no_direct', $assessment],
            default => ['not_viable', 'no_route', $assessment],
        };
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
