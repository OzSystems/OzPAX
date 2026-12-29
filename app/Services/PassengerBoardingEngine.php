<?php

namespace App\Services;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\InternationalDestination;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Support\GreatCircle;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decides which waiting passengers board which flights, one flight at a time:
 * each decision looks only at the flights on the ground at that airport now.
 *
 * A manifest is decided once, when the aircraft starts to move or comes within
 * boarding_lock_minutes_before_deptime of its filed departure time.
 */
class PassengerBoardingEngine
{
    public function __construct(
        private readonly TrafficGraphService $trafficGraph,
    ) {}

    /**
     * Decides the manifest if boarding should lock now. Returns whether it
     * locked; the caller saves boarding_locked_at.
     *
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     */
    public function maybeLockBoarding(
        FlightSession $session,
        ?object $plan,
        int $groundspeed,
        string $reroutedDep,
        string $reroutedArr,
        InternationalDestinationRouter $router,
        array $airportRecords,
        Carbon $now
    ): bool {
        // Pushing back or taxiing (above taxi_groundspeed_kt), or nearly due out
        $moving = $groundspeed > config('passengers.taxi_groundspeed_kt');
        $nearDeptime = $this->withinDeptimeWindow($plan->deptime ?? null, $now);

        if (! $moving && ! $nearDeptime) {
            return false;
        }

        // Nobody ever waits at an international airport, so there's nothing to decide there.
        if (! InternationalDestination::where('icao', $reroutedDep)->exists()) {
            $this->handleBoardingLock($session, $reroutedDep, $reroutedArr, $router, $airportRecords);
        }

        return true;
    }

    /**
     * Boards the manifest and records the decision for the console. Decisions
     * are made once per destination and flights-taken group, not per passenger.
     *
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     */
    private function handleBoardingLock(
        FlightSession $session,
        string $reroutedDep,
        string $reroutedArr,
        InternationalDestinationRouter $router,
        array $airportRecords
    ): void {
        // Event passengers only inside their event's boarding window
        $waiting = Passenger::where('status', 'waiting')->where('current_icao', $reroutedDep)->boardableNow()->get();
        $maxPax = AircraftType::where('icao_type', $session->aircraft_icao)->value('max_pax')
            ?? AircraftType::FALLBACK_MAX_PAX;

        $candidates = [];
        $groups = [];
        $terminusMatches = new Collection;
        $connections = new Collection;

        if ($waiting->isNotEmpty()) {
            $candidates = $this->buildCandidatePool($session, $reroutedDep, $reroutedArr, $router, $airportRecords);

            $airports = Airport::whereIn('icao', array_unique([
                $reroutedDep,
                ...array_column($candidates, 'arr'),
                ...$waiting->pluck('destination_icao')->unique()->all(),
            ]))->get(['icao', 'lat', 'lon', 'tier'])->keyBy('icao');

            $candidates = $this->assessConnections($candidates, $reroutedDep, $airports);

            // Flights each passenger has taken so far, for the max_hops rule.
            $legsTakenByPassenger = PassengerFlightHistory::whereIn('passenger_id', $waiting->pluck('id'))
                ->select('passenger_id', DB::raw('count(*) as legs'))
                ->groupBy('passenger_id')
                ->pluck('legs', 'passenger_id');

            foreach ($waiting as $passenger) {
                $legs = (int) ($legsTakenByPassenger[$passenger->id] ?? 0);
                $isEvent = $passenger->vatsim_event_id !== null;
                $key = $passenger->destination_icao.'|'.$legs.($isEvent ? '|event' : '');

                $groups[$key] ??= $isEvent
                    ? $this->decideEventGroup($passenger->destination_icao, $legs, $candidates, $session->id)
                    : $this->decideGroup($reroutedDep, $passenger->destination_icao, $legs, $candidates, $airports, $session->id);
                $groups[$key]['count']++;

                if ($groups[$key]['outcome'] === 'this') {
                    $groups[$key]['terminus'] ? $terminusMatches->push($passenger) : $connections->push($passenger);
                }
            }
        }

        // Direct passengers are seated first, along with connecting ones who
        // have waited connection_priority_after_hours.
        $priorityAfter = Carbon::now()->subHours((int) config('passengers.connection_priority_after_hours'));
        [$longWaits, $connections] = $connections->partition(
            fn (Passenger $passenger) => $passenger->last_movement_at !== null && $passenger->last_movement_at <= $priorityAfter
        );
        $connections = $connections->values();

        $first = $terminusMatches->merge($longWaits)->values();

        // Event passengers rank with everyone going straight to where this flight lands: whoever has waited
        // longest gets on first, so regular passengers already waiting go before an event's later crowd.
        $selected = $first->contains(fn (Passenger $p) => $p->vatsim_event_id !== null)
            ? $first->sortBy(fn (Passenger $p) => [$p->last_movement_at?->getTimestamp() ?? 0, $p->id])->take($maxPax)->values()
            : $this->fillSeats($first, $maxPax);
        $remainingSeats = $maxPax - $selected->count();

        if ($remainingSeats > 0) {
            $selected = $selected->merge($this->fillSeats($connections, $remainingSeats));
        }

        $now = Carbon::now();

        if ($selected->isNotEmpty()) {
            Passenger::whereIn('id', $selected->pluck('id'))->update([
                'status' => 'boarded',
                'boarded_flight_session_id' => $session->id,
                'last_movement_at' => $now,
                'expires_at' => $this->expiryUnlessEvent($now),
            ]);
        }

        // The console's record must never stop passengers boarding.
        try {
            $decision = BoardingDecision::create([
                'flight_session_id' => $session->id,
                'cid' => $session->cid,
                'callsign' => $session->callsign,
                'dep' => $reroutedDep,
                'arr' => $reroutedArr,
                'aircraft_icao' => $session->aircraft_icao,
                'seats' => $maxPax,
                'waiting' => $waiting->count(),
                'wanted_terminus' => $terminusMatches->count(),
                'wanted_connection' => $connections->count() + $longWaits->count(),
                'boarded' => $selected->count(),
                'candidates' => $candidates,
                'groups' => array_values($groups),
                'decided_at' => $now,
            ]);

            PassengerEvent::record(
                $selected->pluck('id'),
                PassengerEvent::BOARDED,
                $reroutedDep,
                "Boarded {$session->callsign} {$reroutedDep} → {$reroutedArr}",
                $decision->id,
                $now
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * This flight and every other one on the ground here, except any that
     * would land back where they started.
     *
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     * @return array<int, array{session_id: int, callsign: string, arr: string, this: bool}>
     */
    private function buildCandidatePool(
        FlightSession $session,
        string $reroutedDep,
        string $reroutedArr,
        InternationalDestinationRouter $router,
        array $airportRecords
    ): array {
        $pool = [];

        if ($reroutedArr !== $reroutedDep) {
            $pool[] = ['session_id' => $session->id, 'callsign' => $session->callsign, 'arr' => $reroutedArr, 'this' => true];
        }

        // Only flights that can still board: parked at their departure and not yet locked.
        $siblings = FlightSession::where('status', 'on_ground')
            ->where('connected_on_ground', true)
            ->whereNull('boarding_locked_at')
            ->whereNotNull('dep')
            ->whereNotNull('arr')
            ->where('id', '!=', $session->id)
            ->get(['id', 'callsign', 'dep', 'arr']);

        foreach ($siblings as $sibling) {
            $siblingDep = $router->reroute($sibling->dep, $airportRecords);

            if ($siblingDep !== $reroutedDep) {
                continue;
            }

            $siblingArr = $router->reroute($sibling->arr, $airportRecords);

            if ($siblingArr !== null && $siblingArr !== $reroutedDep) {
                $pool[] = ['session_id' => $sibling->id, 'callsign' => $sibling->callsign, 'arr' => $siblingArr, 'this' => false];
            }
        }

        return $pool;
    }

    /**
     * Whether each flight could be a connection from here; 'connect' is null if
     * so, otherwise why not:
     *
     * - international: never connect overseas (a direct flight still boards).
     * - below_hop_tier: lands below hop_min_tier.
     * - weak_leg: this leg was flown fewer than min_connection_flights times.
     *
     * @param  array<int, array{session_id: int, callsign: string, arr: string, this: bool}>  $candidates
     * @param  Collection<string, Airport>  $airports
     * @return array<int, array{session_id: int, callsign: string, arr: string, this: bool, flights: int, tier: ?int, connect: ?string}>
     */
    private function assessConnections(array $candidates, string $current, $airports, ?array $international = null): array
    {
        $edges = $this->trafficGraph->edgeWeights()[$current] ?? [];
        $international ??= InternationalDestination::pluck('icao')->flip()->all();
        $minConnectionFlights = config('passengers.min_connection_flights');

        foreach ($candidates as &$candidate) {
            $candidate['flights'] = (int) ($edges[$candidate['arr']] ?? 0);
            $candidate['tier'] = $airports->get($candidate['arr'])?->tier;
            $candidate['connect'] = match (true) {
                isset($international[$candidate['arr']]) => 'international',
                ! $this->trafficGraph->isHopEligible($candidate['arr']) => 'below_hop_tier',
                $candidate['flights'] < $minConnectionFlights => 'weak_leg',
                default => null,
            };
        }

        return $candidates;
    }

    /**
     * Who would board one flight $dep -> $arr if it were the only one boarding at $dep now, by the same rules as
     * a real boarding lock - for the flight planner. Seats are not applied.
     *
     * @param  iterable<array{dest: string, legs: int, count: int, event?: bool}>  $groups  waiting passengers at $dep (event ones only fly direct)
     * @param  Collection<string, Airport>  $airports  $dep, $arr and every group's destination
     * @param  array<string, mixed>  $international  InternationalDestination icaos as keys
     * @return array{direct: int, connecting: int, vias: array<string, int>}
     */
    public function wouldBoard(string $dep, string $arr, iterable $groups, $airports, array $international): array
    {
        $result = ['direct' => 0, 'connecting' => 0, 'vias' => []];

        if ($arr === $dep) {
            return $result;
        }

        $candidates = $this->assessConnections([['session_id' => 0, 'callsign' => '', 'arr' => $arr, 'this' => true]], $dep, $airports, $international);
        $connectable = $candidates[0]['connect'] === null;

        foreach ($groups as $group) {
            if ($group['dest'] === $arr) {
                $result['direct'] += $group['count'];

                continue;
            }

            if (! $connectable || ! empty($group['event'])) {
                continue;
            }

            if ($this->decideGroup($dep, $group['dest'], (int) $group['legs'], $candidates, $airports, 0)['outcome'] === 'this') {
                $result['connecting'] += $group['count'];
                $result['vias'][$group['dest']] = ($result['vias'][$group['dest']] ?? 0) + $group['count'];
            }
        }

        arsort($result['vias']);

        return $result;
    }

    /**
     * Which flight, if any, passengers here bound for $destination with $legs
     * flights taken should board, with the reason for the console. In order:
     *
     * 1. A flight to their destination wins outright.
     * 2. A connection is only taken if it still fits within max_hops flights.
     * 3. A destination usually flown direct (Tier 1 to Tier 1, or at least
     *    direct_flight_threshold flights) waits for a direct flight.
     * 4. Only flights that can be a connection (assessConnections).
     * 5. Only stops closer to the destination than here; unknown positions are kept.
     * 6. Fewest flights still needed wins; then the likelier direct flight on,
     *    or the chance over every way on (TrafficGraphService::waysOn); ties go
     *    to the busier tier. A stop with no way on is never picked.
     * 7. A connection is only taken if it beats waiting for a direct flight.
     *
     * @param  array<int, array{session_id: int, callsign: string, arr: string, this: bool, flights: int, tier: ?int, connect: ?string}>  $candidates
     * @param  Collection<string, Airport>  $airports
     * @return array<string, mixed> a BoardingDecision group (see that class)
     */
    private function decideGroup(string $current, string $destination, int $legs, array $candidates, $airports, int $thisSessionId): array
    {
        $group = fn (?array $pick, string $reason, string $detail, bool $terminus = false, array $scores = []) => [
            'dest' => $destination,
            'legs' => $legs,
            'count' => 0,
            'outcome' => $pick === null ? 'none' : ($pick['session_id'] === $thisSessionId ? 'this' : 'other'),
            'pick' => $pick['session_id'] ?? null,
            'pick_callsign' => $pick['callsign'] ?? null,
            'pick_arr' => $pick['arr'] ?? null,
            'terminus' => $terminus,
            'reason' => $reason,
            'detail' => $detail,
            'scores' => $scores,
        ];

        if ($candidates === []) {
            return $group(null, 'no_flights', 'No other flight on the ground here is going anywhere.');
        }

        foreach ($candidates as $candidate) {
            if ($candidate['arr'] === $destination) {
                return $group($candidate, 'direct', "{$candidate['callsign']} flies straight to {$destination}.", true);
            }
        }

        $maxHops = (int) config('passengers.max_hops');
        $hopsLeft = $maxHops - $legs - 1;

        if ($hopsLeft < 1) {
            return $group(null, 'out_of_flights', "Has taken {$legs} of {$maxHops} flights, so only a flight straight to {$destination} will do.");
        }

        $currentTier = $airports->get($current)?->tier;
        $destinationTier = $airports->get($destination)?->tier;
        $directWeight = $this->trafficGraph->edgeWeights()[$current][$destination] ?? 0;
        $threshold = config('passengers.direct_flight_threshold');

        if ($currentTier === 1 && $destinationTier === 1) {
            return $group(null, 'holds_for_direct', "{$current} and {$destination} are both Tier 1, so waits for a direct flight.");
        }

        if ($directWeight >= $threshold) {
            return $group(null, 'holds_for_direct', "{$directWeight} direct {$current}–{$destination} flights in the last 8 weeks (at least {$threshold}), so waits for a direct flight.");
        }

        $connectable = array_values(array_filter($candidates, fn (array $candidate) => $candidate['connect'] === null));

        if ($connectable === []) {
            return $group(null, 'no_connection', 'No flight here can be a connection: '.$this->describeUnconnectable($candidates).'.');
        }

        $scores = [];
        $closer = [];
        $currentDistance = $this->distanceNm($current, $destination, $airports);

        foreach ($connectable as $candidate) {
            $distance = $this->distanceNm($candidate['arr'], $destination, $airports);

            if ($currentDistance !== null && $distance !== null && $distance >= $currentDistance) {
                $scores[] = ['session_id' => $candidate['session_id'], 'score' => 'farther'];
            } else {
                $closer[] = $candidate;
            }
        }

        if ($closer === []) {
            return $group(null, 'all_farther', "Every possible connection lands farther from {$destination} than {$current} is.", false, $scores);
        }

        $edges = $this->trafficGraph->edgeWeights();
        $minConnectionFlights = config('passengers.min_connection_flights');
        $best = [];
        $bestRank = null;
        $bestChance = 0.0;

        foreach ($closer as $candidate) {
            // Flights still needed after this one: 1 with a direct route on, else 2 or more.
            $directOnward = (int) ($edges[$candidate['arr']][$destination] ?? 0);
            $needed = $directOnward >= $minConnectionFlights ? 1 : 2;
            $ways = $this->trafficGraph->waysOn($candidate['arr'], $destination, $hopsLeft, $current);
            $chance = $ways['qualifies'] ? $ways['chance'] : 0.0;
            $directOn = $needed === 1 ? TrafficGraphService::legChance($directOnward) : null;

            $scores[] = [
                'session_id' => $candidate['session_id'],
                'chance' => round($chance * 100, 1),
                'flights' => $chance > 0 ? $needed : null,
                'direct_on' => $directOn !== null ? round($directOn * 100, 1) : null,
            ];

            if ($chance <= 0) {
                continue;
            }

            $rank = TrafficGraphService::stopRank($needed, (float) $directOn, $chance);

            if ($bestRank === null || $rank > $bestRank) {
                $best = [$candidate];
                $bestRank = $rank;
                $bestChance = $chance;
            } elseif ($rank === $bestRank) {
                $best[] = $candidate;
            }
        }

        if ($best === []) {
            $onwardText = $hopsLeft === 1
                ? "a direct flight on to {$destination} (flown at least {$minConnectionFlights} times in 8 weeks)"
                : "a route on to {$destination} within {$hopsLeft} flights";

            return $group(null, 'no_onward_route', "None of the stops a flight here lands at has {$onwardText}.", false, $scores);
        }

        $needed = -$bestRank[0];
        // Every way on from the stop, for weighing it against waiting for a direct flight
        $bestPercent = round($bestChance * 100);

        // Holding out: waiting here for a direct flight is likelier to get them there than this connection
        $directChance = TrafficGraphService::legChance((int) $directWeight);

        if ($directChance >= $bestChance) {
            $directPercent = round($directChance * 100);

            return $group(null, 'holds_for_direct', "Waiting for a direct flight ({$directWeight} {$current}–{$destination} in 8 weeks, {$directPercent}% likely) beats the best connection ({$bestPercent}%).", false, $scores);
        }

        usort($best, fn (array $a, array $b) => ($a['tier'] ?? 5) <=> ($b['tier'] ?? 5));
        $pick = $best[0];
        $tieNote = count($best) > 1 ? ', tied with '.(count($best) - 1).' other(s) and picked for being the busier airport' : '';
        $then = $needed === 1
            ? 'a direct flight on to '.$destination.' ('.round($bestRank[1] * 100).'% likely)'
            : "a route on to {$destination} via another stop";

        return $group($pick, 'connection', "Connects via {$pick['arr']} on {$pick['callsign']}, then {$then}: {$bestPercent}% likely to get there, counting every way on from {$pick['arr']}{$tieNote}.", false, $scores);
    }

    /**
     * Event passengers fly straight to their destination or not at all: no connections.
     *
     * @param  array<int, array{session_id: int, callsign: string, arr: string, this: bool}>  $candidates
     * @return array<string, mixed> a BoardingDecision group
     */
    private function decideEventGroup(string $destination, int $legs, array $candidates, int $thisSessionId): array
    {
        $pick = collect($candidates)->first(fn (array $c) => $c['arr'] === $destination);

        return [
            'dest' => $destination,
            'legs' => $legs,
            'count' => 0,
            'event' => true,
            'outcome' => $pick === null ? 'none' : ($pick['session_id'] === $thisSessionId ? 'this' : 'other'),
            'pick' => $pick['session_id'] ?? null,
            'pick_callsign' => $pick['callsign'] ?? null,
            'pick_arr' => $pick['arr'] ?? null,
            'terminus' => $pick !== null,
            'reason' => $pick === null ? 'event_direct_only' : 'direct',
            'detail' => $pick === null
                ? "Event passengers, so only a flight straight to {$destination} will do."
                : "Event passengers: {$pick['callsign']} flies straight to {$destination}.",
            'scores' => [],
        ];
    }

    /**
     * A new expiry of expiry_days from now, except for an event passenger, whose expiry is their event's end.
     */
    private function expiryUnlessEvent(Carbon $now): Expression
    {
        $grammar = DB::connection()->getQueryGrammar();

        return DB::raw('case when vatsim_event_id is null then '.$grammar->quoteString($now->copy()->addDays(config('passengers.expiry_days'))->format('Y-m-d H:i:s')).' else expires_at end');
    }

    /** @param  array<int, array{arr: string, connect: ?string}>  $candidates */
    private function describeUnconnectable(array $candidates): string
    {
        $why = [
            'international' => 'international',
            'below_hop_tier' => 'too quiet to connect at',
            'weak_leg' => 'leg flown too rarely',
        ];

        return collect($candidates)
            ->filter(fn (array $candidate) => $candidate['connect'] !== null)
            ->map(fn (array $candidate) => "{$candidate['arr']} ({$why[$candidate['connect']]})")
            ->unique()
            ->take(6)
            ->implode(', ');
    }

    /**
     * @param  Collection<string, Airport>  $airports
     */
    private function distanceNm(string $fromIcao, string $toIcao, $airports): ?float
    {
        $from = $airports->get($fromIcao);
        $to = $airports->get($toIcao);

        if ($from === null || $to === null) {
            return null;
        }

        return GreatCircle::distanceNm((float) $from->lat, (float) $from->lon, (float) $to->lat, (float) $to->lon);
    }

    /**
     * Weighted sample without replacement (Efraimidis-Spirakis), weighted by
     * how long each passenger has waited.
     *
     * @param  Collection<int, Passenger>  $passengers
     * @return Collection<int, Passenger>
     */
    private function fillSeats(Collection $passengers, int $seatsAvailable): Collection
    {
        if ($seatsAvailable <= 0 || $passengers->isEmpty()) {
            return new Collection;
        }

        if ($passengers->count() <= $seatsAvailable) {
            return $passengers;
        }

        $now = Carbon::now();

        return $passengers
            ->map(function (Passenger $passenger) use ($now) {
                // Carbon 3's diffIn*() is signed, hence the absolute flag.
                $waitedSeconds = max(1, (int) $now->diffInSeconds($passenger->last_movement_at ?? $now, true));
                $u = mt_rand(1, mt_getrandmax() - 1) / mt_getrandmax();

                // ln(u)/w orders like u^(1/w) without collapsing toward 1 for long waits.
                return ['passenger' => $passenger, 'key' => log($u) / $waitedSeconds];
            })
            ->sortByDesc('key')
            ->take($seatsAvailable)
            ->pluck('passenger')
            ->values();
    }

    private function withinDeptimeWindow(?string $deptime, Carbon $now): bool
    {
        $boards = $this->boardingTime($deptime, $now);

        return $boards !== null && $now->greaterThanOrEqualTo($boards);
    }

    /**
     * When a flight still parked boards, from its filed departure time; null if none is filed. deptime is HHMM UTC
     * with no date; more than 6 hours past means tomorrow.
     */
    public function boardingTime(?string $deptime, Carbon $now): ?Carbon
    {
        if (empty($deptime) || $deptime === '0000') {
            return null;
        }

        $deptime = str_pad((string) $deptime, 4, '0', STR_PAD_LEFT);

        if (! preg_match('/^\d{4}$/', $deptime)) {
            return null;
        }

        $hours = (int) substr($deptime, 0, 2);
        $minutes = (int) substr($deptime, 2, 2);

        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        $filed = $now->copy()->setTime($hours, $minutes, 0);

        if ($filed->lt($now->copy()->subHours(6))) {
            $filed->addDay();
        }

        return $filed->subMinutes(config('passengers.boarding_lock_minutes_before_deptime'));
    }

    /**
     * A flight landed: log the leg and move each passenger on, to waiting at
     * the new airport or completed. origin_icao moves with them, so a later
     * disconnect returns them to their last stop; the trip's real start is in
     * the first passenger_flight_history row.
     */
    public function handleLegCompleted(FlightSession $session, Flight $flight): void
    {
        $manifest = Passenger::where('boarded_flight_session_id', $session->id)->get();

        if ($manifest->isEmpty()) {
            return;
        }

        $now = Carbon::now();
        $expiresAt = $now->copy()->addDays(config('passengers.expiry_days'));

        foreach ($manifest as $passenger) {
            PassengerFlightHistory::create([
                'passenger_id' => $passenger->id,
                'flight_id' => $flight->id,
                'callsign' => $session->callsign,
                'dep' => $flight->dep,
                'arr' => $flight->arr,
                'aircraft_icao' => $session->aircraft_icao,
                'departed_at' => $flight->departed_at,
                'landed_at' => $flight->landed_at,
            ]);

            $reachedDestination = $flight->arr === $passenger->destination_icao;

            $passenger->update([
                'origin_icao' => $flight->arr,
                'current_icao' => $flight->arr,
                'boarded_flight_session_id' => null,
                'status' => $reachedDestination ? 'completed' : 'waiting',
                'last_movement_at' => $now,
                // An event passenger keeps their event's end
                'expires_at' => $passenger->vatsim_event_id === null ? $expiresAt : $passenger->expires_at,
            ]);

        }
    }

    /**
     * A flight disconnected or its landing couldn't be counted: everyone on
     * board goes back to waiting at their origin.
     */
    public function handleDisconnect(FlightSession $session, ?string $why = null): void
    {
        $ids = Passenger::where('boarded_flight_session_id', $session->id)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        $now = Carbon::now();

        Passenger::whereIn('id', $ids)->update([
            'status' => 'waiting',
            'current_icao' => DB::raw('origin_icao'),
            'boarded_flight_session_id' => null,
            'last_movement_at' => $now,
            'expires_at' => $this->expiryUnlessEvent($now),
        ]);

        PassengerEvent::record($ids, PassengerEvent::RETURNED, null, $why ?? "{$session->callsign} disconnected before landing, so back on the ground where they boarded.");
    }

    /**
     * Safety net: boarded passengers whose session is gone are treated as a
     * disconnect, or they would stay boarded forever.
     *
     * @return int Passengers recovered.
     */
    public function recoverOrphanedBoarded(): int
    {
        $ids = Passenger::where('status', 'boarded')->whereDoesntHave('boardedSession')->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        $now = Carbon::now();

        Passenger::whereIn('id', $ids)->update([
            'status' => 'waiting',
            'current_icao' => DB::raw('origin_icao'),
            'boarded_flight_session_id' => null,
            'last_movement_at' => $now,
            'expires_at' => $this->expiryUnlessEvent($now),
        ]);

        PassengerEvent::record($ids, PassengerEvent::RETURNED, null, 'Their flight was no longer being tracked, so back on the ground where they boarded.');

        return $ids->count();
    }
}
