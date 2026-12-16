<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\FlightSession;
use App\Models\InternationalDestination;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Support\GreatCircle;
use Illuminate\Support\Collection;

/**
 * Every way a waiting passenger could get to their destination from where they are, by the same rules
 * PassengerBoardingEngine::decideGroup boards them by - but weighed against every airport the traffic graph knows,
 * not just the flights on the ground right now. For the live map's "visualise all options" (developers only).
 *
 * The direct route is the passenger's own destination, flown at any count. A stop qualifies as a connection only if
 * the passenger has flights to spare, isn't holding out for a direct flight, and the stop passes every rule the
 * boarding engine applies to a flight landing there: not an international hub, busy enough to connect at
 * (hop_min_tier), a leg flown at least min_connection_flights times, closer to the destination than here, a route
 * on from it within the flights left, and likelier to get them there than waiting for a direct flight. Stops that fail
 * are counted by reason. With two flights to spare after the first, each stop also lists the second stops it leads to.
 *
 * Every route carries its chance of getting there (TrafficGraphService::legChance, multiplied over its legs), and the
 * stops come in the order boarding ranks them: a direct route on first, then the likeliest.
 */
class PassengerOptions
{
    public function __construct(private readonly TrafficGraphService $graph) {}

    /** @var array<string, true>|null */
    private ?array $international = null;

    /** @return array<string, mixed> */
    public function for(Passenger $passenger): array
    {
        $legs = PassengerFlightHistory::where('passenger_id', $passenger->id)->count();
        $assessment = $this->assess($passenger->current_icao, $passenger->destination_icao, $legs);

        $current = $assessment['current'];
        $destination = $assessment['destination'];
        $vias = $assessment['vias'];
        $connectionsBlocked = $assessment['connections_blocked'];
        $ruledOut = $assessment['ruled_out'];
        $maxHops = $assessment['max_hops'];
        $minConnectionFlights = $assessment['min_connection_flights'];
        $directFlights = $assessment['direct']['flights'];
        $otherWay = $assessment['direct']['other_way'];
        // Flights that could carry them right now, and flights in the air on one of these legs
        $legPairs = [$current.'>'.$destination => true];

        $stops = [];

        foreach ($vias as $via) {
            $stops[$via['icao']] = true;
            $legPairs[$current.'>'.$via['icao']] = true;

            if ($via['direct_on'] !== null) {
                $legPairs[$via['icao'].'>'.$destination] = true;
            }

            foreach ($via['then'] as $then) {
                $stops[$then['icao']] = true;
                $legPairs[$via['icao'].'>'.$then['icao']] = true;
                $legPairs[$then['icao'].'>'.$destination] = true;
            }
        }

        $stops = array_keys($stops);

        $sessions = FlightSession::whereIn('dep', array_unique([$current, ...$stops]))
            ->whereIn('status', ['on_ground', 'airborne'])
            ->get(['callsign', 'dep', 'arr', 'status', 'connected_on_ground', 'boarding_locked_at']);

        $onGroundNow = $sessions
            ->filter(fn ($s) => $s->status === 'on_ground' && $s->dep === $current && $s->connected_on_ground && $s->boarding_locked_at === null)
            ->map(fn ($s) => ['callsign' => $s->callsign, 'arr' => $s->arr])
            ->values();

        $airborne = $sessions
            ->filter(fn ($s) => $s->status === 'airborne' && isset($legPairs[$s->dep.'>'.$s->arr]))
            ->pluck('callsign')
            ->values();

        $routeAirports = Airport::whereIn('icao', array_unique([$current, $destination, ...$stops]))
            ->where(fn ($q) => $q->where('lat', '!=', 0)->orWhere('lon', '!=', 0))
            ->get(['icao', 'name', 'tier', 'lat', 'lon']);
        $coords = $routeAirports->mapWithKeys(fn (Airport $a) => [$a->icao => [(float) $a->lon, (float) $a->lat]]);

        return [
            'current' => $current,
            'destination' => $destination,
            'legs' => $legs,
            'max_hops' => $maxHops,
            'min_connection_flights' => $minConnectionFlights,
            'direct' => ['flights' => $directFlights, 'other_way' => $otherWay, 'chance' => $assessment['direct']['chance'], 'on_ground' => $onGroundNow->where('arr', $destination)->pluck('callsign')->values()],
            'connections_blocked' => $connectionsBlocked,
            'vias' => array_map(fn (array $via) => $via + [
                'on_ground' => $onGroundNow->where('arr', $via['icao'])->pluck('callsign')->values(),
            ], $vias),
            'ruled_out' => $ruledOut,
            'airborne' => $airborne,
            'coords' => $coords,
            // So the map can mark an airport on a route even with nothing flying to, from or waiting at it now
            'airports' => $routeAirports->mapWithKeys(fn (Airport $a) => [$a->icao => ['name' => $a->name, 'tier' => $a->tier]]),
        ];
    }

    /**
     * The rules alone, for one trip: what the direct route and every stop on the network offer a passenger at
     * $current bound for $destination who has flown $legs flights. No live flights - see for() - so it's cheap enough
     * to run over every itinerary (ItineraryViability). $airports, when given, must hold every airport flown to from
     * $current and both ends.
     *
     * @param  Collection<string, Airport>|null  $airports
     * @return array{current: string, destination: string, legs: int, max_hops: int, hops_left: int, min_connection_flights: int, direct: array{flights: int, other_way: int}, connections_blocked: ?string, vias: array<int, array<string, mixed>>, ruled_out: array<string, int>}
     */
    public function assess(string $current, string $destination, int $legs, ?Collection $airports = null): array
    {
        $edges = $this->graph->edgeWeights();
        $fromHere = $edges[$current] ?? [];

        $maxHops = (int) config('passengers.max_hops');
        $hopsLeft = $maxHops - $legs - 1;
        // Every count is of flights flown the passenger's way (see TrafficGraphService::edgeWeights). The other way
        // is only shown, so it's clear when a route is flown, just not their way.
        $directFlights = (int) ($fromHere[$destination] ?? 0);
        $otherWay = (int) ($edges[$destination][$current] ?? 0);
        $threshold = (int) config('passengers.direct_flight_threshold');
        $minConnectionFlights = (int) config('passengers.min_connection_flights');

        $airports ??= Airport::whereIn('icao', array_unique([
            $current, $destination, ...array_keys($fromHere),
            ...array_merge([], ...array_map(fn (string $via) => array_keys($edges[$via] ?? []), array_keys($fromHere))),
        ]))
            ->get(['icao', 'name', 'lat', 'lon', 'tier'])
            ->keyBy('icao');

        $tier1Pair = $airports->get($current)?->tier === 1 && $airports->get($destination)?->tier === 1;

        $connectionsBlocked = match (true) {
            $hopsLeft < 1 => "Has taken {$legs} of {$maxHops} flights, so only a flight straight to {$destination} will do.",
            $tier1Pair => "{$current} and {$destination} are both Tier 1, so waits for a direct flight.",
            $directFlights >= $threshold => "{$directFlights} direct flights {$current} → {$destination} in 8 weeks (at least {$threshold}), so waits for a direct flight.",
            default => null,
        };

        $international = $this->international ??= InternationalDestination::pluck('icao')->flip()->all();
        $currentDistance = $this->distance($current, $destination, $airports);
        $directChance = TrafficGraphService::legChance($directFlights);

        $vias = [];
        $ruledOut = [];

        foreach ($fromHere as $via => $flights) {
            $via = (string) $via;

            if ($via === $destination || $via === $current) {
                continue;
            }

            $distance = $this->distance($via, $destination, $airports);
            $secondLeg = (int) ($edges[$via][$destination] ?? 0);

            // As boarding ranks it (PassengerBoardingEngine::decideGroup): a direct route on first, else via another
            // stop - then the likelier, counting every way on from the stop
            $needed = $secondLeg >= $minConnectionFlights ? 1 : 2;
            $ways = $hopsLeft >= 1 ? $this->graph->waysOn($via, $destination, $hopsLeft, $current) : null;
            $onwardChance = $ways !== null && $ways['qualifies'] ? $ways['chance'] : 0.0;

            $reason = match (true) {
                isset($international[$via]) => 'international',
                ! $this->graph->isHopEligible($via) => 'below_hop_tier',
                $flights < $minConnectionFlights => 'weak_leg',
                $currentDistance !== null && $distance !== null && $distance >= $currentDistance => 'farther',
                $onwardChance <= 0 => 'no_onward_route',
                $directChance >= $onwardChance => 'direct_likelier',
                default => null,
            };

            if ($reason !== null) {
                $ruledOut[$reason] = ($ruledOut[$reason] ?? 0) + 1;

                continue;
            }

            $firstChance = TrafficGraphService::legChance((int) $flights);
            $directOnChance = $needed === 1 ? TrafficGraphService::legChance($secondLeg) : 0.0;

            $vias[] = [
                'icao' => $via,
                'tier' => $airports->get($via)?->tier,
                'first_leg' => (int) $flights,
                'second_leg' => $secondLeg,
                'flights_after' => $needed,
                'direct_onward' => $needed === 1,
                // Boarding ranks a stop with a direct route on by that flight's chance alone
                'direct_on_chance' => $needed === 1 ? round($directOnChance * 100, 1) : null,
                'rank_key' => TrafficGraphService::stopRank($needed, $directOnChance, $onwardChance),
                // Every way on from the stop counted (TrafficGraphService::waysOn)
                'onward_chance' => round($onwardChance * 100, 1),
                // Of getting there from here: the first leg's chance too
                'chance' => round($firstChance * $onwardChance * 100, 1),
                // Each way on as a route of its own, with its chance from here: straight on (if ever flown - however
                // few, boarding takes it), then each second stop
                'direct_on' => $secondLeg > 0 ? ['flights' => $secondLeg, 'chance' => round($firstChance * TrafficGraphService::legChance($secondLeg) * 100, 1)] : null,
                'then' => array_map(fn (array $stop) => [
                    'icao' => $stop['icao'],
                    'tier' => $airports->get($stop['icao'])?->tier,
                    'leg' => $stop['leg'],
                    'last_leg' => $stop['last_leg'],
                    'chance' => round($firstChance * $stop['chance'] * 100, 1),
                ], $ways['stops'] ?? []),
            ];
        }

        // Boarding's order (TrafficGraphService::stopRank), numbered: the stop a passenger would fly to first if a
        // flight to every one of them were on the ground at once
        usort($vias, fn (array $a, array $b) => $b['rank_key'] <=> $a['rank_key']);

        foreach ($vias as $i => &$via) {
            $via['choice'] = $i + 1;
            unset($via['rank_key']);
        }
        unset($via);

        // Holding out for a direct flight (or out of flights): no stop is an option at all
        if ($connectionsBlocked !== null) {
            $vias = [];
            $ruledOut = [];
        }

        return [
            'current' => $current,
            'destination' => $destination,
            'legs' => $legs,
            'max_hops' => $maxHops,
            'hops_left' => $hopsLeft,
            'min_connection_flights' => $minConnectionFlights,
            'direct' => ['flights' => $directFlights, 'other_way' => $otherWay, 'chance' => round($directChance * 100, 1)],
            'connections_blocked' => $connectionsBlocked,
            'vias' => $vias,
            'ruled_out' => $ruledOut,
        ];
    }

    /** @param  Collection<string, Airport>  $airports */
    private function distance(string $from, string $to, $airports): ?float
    {
        $a = $airports->get($from);
        $b = $airports->get($to);

        if ($a === null || $b === null) {
            return null;
        }

        return GreatCircle::distanceNm((float) $a->lat, (float) $a->lon, (float) $b->lat, (float) $b->lon);
    }
}
