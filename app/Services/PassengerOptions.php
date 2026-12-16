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
 * (hop_min_tier), a leg flown at least min_connection_flights times, closer to the destination than here, and a route
 * on from it within the flights left. Stops that fail are counted by reason.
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

        foreach ($vias as $via) {
            $legPairs[$current.'>'.$via['icao']] = true;
            $legPairs[$via['icao'].'>'.$destination] = true;
        }

        $sessions = FlightSession::whereIn('dep', array_unique(array_merge([$current], array_column($vias, 'icao'))))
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

        $coords = Airport::whereIn('icao', array_unique([$current, $destination, ...array_column($vias, 'icao')]))
            ->where(fn ($q) => $q->where('lat', '!=', 0)->orWhere('lon', '!=', 0))
            ->get(['icao', 'lat', 'lon'])
            ->mapWithKeys(fn (Airport $a) => [$a->icao => [(float) $a->lon, (float) $a->lat]]);

        return [
            'current' => $current,
            'destination' => $destination,
            'legs' => $legs,
            'max_hops' => $maxHops,
            'min_connection_flights' => $minConnectionFlights,
            'direct' => ['flights' => $directFlights, 'other_way' => $otherWay, 'on_ground' => $onGroundNow->where('arr', $destination)->pluck('callsign')->values()],
            'connections_blocked' => $connectionsBlocked,
            'vias' => array_map(fn (array $via) => $via + [
                'on_ground' => $onGroundNow->where('arr', $via['icao'])->pluck('callsign')->values(),
            ], $vias),
            'ruled_out' => $ruledOut,
            'airborne' => $airborne,
            'coords' => $coords,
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

        $airports ??= Airport::whereIn('icao', array_unique([$current, $destination, ...array_keys($fromHere)]))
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
        $onward = $hopsLeft >= 1 ? $this->graph->onwardConnectionMatrix($current, $hopsLeft) : [];
        $currentDistance = $this->distance($current, $destination, $airports);

        $vias = [];
        $ruledOut = [];

        foreach ($fromHere as $via => $flights) {
            if ($via === $destination || $via === $current) {
                continue;
            }

            $distance = $this->distance($via, $destination, $airports);
            $score = (int) ($onward[$via][$destination] ?? 0);

            $reason = match (true) {
                isset($international[$via]) => 'international',
                ! $this->graph->isHopEligible($via) => 'below_hop_tier',
                $flights < $minConnectionFlights => 'weak_leg',
                $currentDistance !== null && $distance !== null && $distance >= $currentDistance => 'farther',
                $score <= 0 => 'no_onward_route',
                default => null,
            };

            if ($reason !== null) {
                $ruledOut[$reason] = ($ruledOut[$reason] ?? 0) + 1;

                continue;
            }

            $vias[] = [
                'icao' => $via,
                'tier' => $airports->get($via)?->tier,
                'first_leg' => (int) $flights,
                'second_leg' => (int) ($edges[$via][$destination] ?? 0),
                'score' => $score,
            ];
        }

        usort($vias, fn (array $a, array $b) => $b['score'] <=> $a['score']);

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
            'direct' => ['flights' => $directFlights, 'other_way' => $otherWay],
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
