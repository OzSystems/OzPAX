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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decides, live, which waiting passengers board which real VATSIM flights -
 * called from three exact points in RecordVatsimFlights where it already
 * observes the relevant session state transitions. A passenger's itinerary
 * is only ever an origin/destination pair (see GeneratePassengerItineraries)
 * - the actual route is discovered here, one hop at a time: every time a
 * flight's manifest is decided, the decision only ever looks at flights
 * currently on the ground *right now* at that one airport, never planning
 * further ahead than the immediate next leg.
 *
 * Boarding lock timing: a session's manifest is decided once, at whichever
 * of two triggers fires first - the aircraft starting to move on the ground,
 * or the current time coming within config('passengers.boarding_lock_minutes_before_deptime')
 * minutes of its filed departure time - never at the moment liftoff is
 * witnessed (by then the aircraft may have been taxiing for minutes, too
 * late for a realistic boarding cutoff). See maybeLockBoarding().
 */
class PassengerBoardingEngine
{
    public function __construct(
        private readonly TrafficGraphService $trafficGraph,
    ) {}

    /**
     * Checks whether this session's boarding should lock on this poll, and
     * if so, decides and commits its manifest. Returns whether a lock
     * happened (the caller is responsible for persisting boarding_locked_at
     * on the session - this method never saves the session itself).
     *
     * @param  array<string, array{lat: float, lon: float, altitude: ?int, altitude_checked_at: ?Carbon}>  $airportRecords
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

        // Only a flight leaving a VATPAC airport (domestic or outbound) has a manifest to decide: passengers start at
        // VATPAC airports and never connect at an international one, so nobody is ever waiting at one. A flight
        // leaving one still closes its doors, with nothing decided and nothing recorded for the console.
        if (! InternationalDestination::where('icao', $reroutedDep)->exists()) {
            $this->handleBoardingLock($session, $reroutedDep, $reroutedArr, $router, $airportRecords);
        }

        return true;
    }

    /**
     * Decides and commits this flight's manifest, and records how it was decided for the passenger decision console
     * (BoardingDecision; who won a seat is a PassengerEvent).
     *
     * Every waiting passenger here shares a current airport and the same flights on the ground, so the decision only
     * differs by destination and by flights already taken. It is worked out once per such group, not once per
     * passenger - an airport can have thousands waiting.
     *
     * @param  array<string, array{lat: float, lon: float, altitude: ?int, altitude_checked_at: ?Carbon}>  $airportRecords
     */
    private function handleBoardingLock(
        FlightSession $session,
        string $reroutedDep,
        string $reroutedArr,
        InternationalDestinationRouter $router,
        array $airportRecords
    ): void {
        $waiting = Passenger::where('status', 'waiting')->where('current_icao', $reroutedDep)->get();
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

            // How many real flights each waiting passenger has already taken on
            // their CURRENT itinerary - see decideGroup's max_hops rule.
            // passenger_flight_history is the only durable record of this, and a
            // passenger row is never reused across itineraries.
            $legsTakenByPassenger = PassengerFlightHistory::whereIn('passenger_id', $waiting->pluck('id'))
                ->select('passenger_id', DB::raw('count(*) as legs'))
                ->groupBy('passenger_id')
                ->pluck('legs', 'passenger_id');

            foreach ($waiting as $passenger) {
                $legs = (int) ($legsTakenByPassenger[$passenger->id] ?? 0);
                $key = $passenger->destination_icao.'|'.$legs;

                $groups[$key] ??= $this->decideGroup($reroutedDep, $passenger->destination_icao, $legs, $candidates, $airports, $session->id);
                $groups[$key]['count']++;

                if ($groups[$key]['outcome'] === 'this') {
                    $groups[$key]['terminus'] ? $terminusMatches->push($passenger) : $connections->push($passenger);
                }
            }
        }

        // Anyone flying straight to their destination is seated before anyone connecting - except a connecting
        // passenger who has already waited connection_priority_after_hours here, who competes for the first seats
        // alongside them (still weighted by how long each has waited, see fillSeats).
        $priorityAfter = Carbon::now()->subHours((int) config('passengers.connection_priority_after_hours'));
        [$longWaits, $connections] = $connections->partition(
            fn (Passenger $passenger) => $passenger->last_movement_at !== null && $passenger->last_movement_at <= $priorityAfter
        );
        $connections = $connections->values();

        $selected = $this->fillSeats($terminusMatches->merge($longWaits)->values(), $maxPax);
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
                'expires_at' => $now->copy()->addDays(config('passengers.expiry_days')),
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
     * Every other on-ground session departing from the same (rerouted)
     * airport, evaluated fresh on every call - no persisted preference
     * state, so this always reflects exactly what's on the ground right
     * now. Self-loops (a candidate arriving back at its own departure
     * airport) are excluded - never a useful connection.
     *
     * @param  array<string, array{lat: float, lon: float, altitude: ?int, altitude_checked_at: ?Carbon}>  $airportRecords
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

        // Only siblings that could genuinely still take passengers count as
        // alternatives: connected_on_ground (actually parked at their filed
        // departure - excludes e.g. a pilot sitting at their ARRIVAL field
        // after landing with the old plan still filed, whose dep still says
        // this airport) and not yet locked (a locked manifest never
        // re-evaluates, so it will never board anyone else). Without this,
        // a passenger could "prefer" a sibling that can never carry them,
        // skip this real flight, and then miss that one too.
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
     * Whether each flight on the ground could be a CONNECTION from here at all, which depends only on the flight and
     * this airport, never on the passenger - so it's settled once per lock. 'connect' is null when it could, otherwise
     * why not:
     *
     * - international: it lands at a curated international_destinations hub. Every dep/arr has already been collapsed
     *   by InternationalDestinationRouter to the nearest curated hub, so there is no real network data behind a route
     *   between two overseas hubs, only incidental shared domestic connectivity - a passenger bound for Honolulu must
     *   never connect via Singapore. A flight straight to the passenger's own destination is still boarded (rule 1).
     * - below_hop_tier: it lands below config('passengers.hop_min_tier'), which the traffic graph never routes
     *   through (see TrafficGraphService).
     * - weak_leg: this leg has been flown fewer than config('passengers.min_connection_flights') times in the
     *   trailing window - not a connection anyone could expect to catch. Without this a passenger at YPAD could board
     *   YPAD->YAYE purely because YAYE scores well onward, with no YPAD->YAYE flights on record.
     *
     * @param  array<int, array{session_id: int, callsign: string, arr: string, this: bool}>  $candidates
     * @param  Collection<string, Airport>  $airports
     * @return array<int, array{session_id: int, callsign: string, arr: string, this: bool, flights: int, tier: ?int, connect: ?string}>
     */
    private function assessConnections(array $candidates, string $current, $airports): array
    {
        $edges = $this->trafficGraph->edgeWeights()[$current] ?? [];
        $international = InternationalDestination::pluck('icao')->flip()->all();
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
     * What every waiting passenger at $current bound for $destination, with $legs flights already taken, picks from
     * the flights on the ground - with the reason, for the console. In order:
     *
     * 1. Any flight to their destination wins outright (is_terminus) - the first one, so this flight when it is one.
     * 2. A connection always means at least one more flight after it, so one is only taken while that still fits in
     *    config('passengers.max_hops') flights. With 3, anyone who has flown twice must be on a flight to their
     *    destination. Without this a passenger finding a real (but wrong-direction) connection at every stop could
     *    ride any number of flights, since no decision plans more than one flight ahead.
     * 3. A destination normally served direct - a Tier 1 to Tier 1 pair, or config('passengers.direct_flight_threshold')
     *    or more direct flights on record - is worth holding out for rather than connecting.
     * 4. Only flights that could be a connection from here at all (assessConnections).
     * 5. Only flights that land closer (great-circle) to the destination than here. Otherwise a spoke with one strong
     *    edge to a hub inherits that hub's whole reach and scores as a connection - e.g. YMML->YMHB once carried 189
     *    passengers bound all over the world, because Hobart's real link to Sydney "proves" a route almost anywhere.
     *    A stop with no coordinates on record is kept: unknown isn't evidence of being farther away.
     * 6. Ranked by the fewest flights still needed after it - a stop with a direct route on (flown at least
     *    min_connection_flights times their way) beats one that needs another stop, even if the trip was generated
     *    as a two-stop. Among stops with a direct route on, the likelier direct flight on wins, every way on only
     *    breaking ties; among the rest, the chance of getting there from where it lands, counting every way on
     *    (TrafficGraphService::waysOn: a direct flight on at any count, and each next stop that passes these rules,
     *    never back through here), ties going to the busier (lower) tier. A stop needs at least one way on with every
     *    leg flown at least min_connection_flights times to count at all. No route on at all means the passenger waits rather than guessing, and
     *    ExpireStrandedPassengers strands anyone whose destination is unreachable anyway.
     * 7. Waiting is a choice too: a connection is only taken if its chance beats waiting here for a direct flight
     *    (the direct route's legChance).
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
            // Flights still needed after this one: 1 if a direct route on clears the minimum, else 2 (or more) via
            // another stop. Ranked by TrafficGraphService::stopRank: fewer flights first; with one more, by that
            // direct flight's chance; with two, by every way on from where it lands.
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
     * Weighted random selection without replacement (Efraimidis-Spirakis),
     * weighted by how long each passenger has been waiting at their current
     * stop - the standard approach for "sample K of N, biased by weight, in
     * one pass" without needing repeated re-normalisation.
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
                // Carbon 3's diffIn*() is signed ($now->diffInSeconds($past)
                // is negative), so the absolute flag is required - without
                // it every passenger floored to a weight of 1 and selection
                // was uniform rather than biased toward the longest-waiting.
                $waitedSeconds = max(1, (int) $now->diffInSeconds($passenger->last_movement_at ?? $now, true));
                $u = mt_rand(1, mt_getrandmax() - 1) / mt_getrandmax();

                // ln(u)/w orders identically to u^(1/w) but avoids every key
                // collapsing toward 1.0 for week-long waits.
                return ['passenger' => $passenger, 'key' => log($u) / $waitedSeconds];
            })
            ->sortByDesc('key')
            ->take($seatsAvailable)
            ->pluck('passenger')
            ->values();
    }

    /**
     * VATSIM's filed deptime is a bare HHMM UTC string with no date. If the
     * parsed time looks well in the past relative to now, it's assumed to
     * mean tomorrow (handles a flight filed just before UTC midnight that
     * hasn't pushed back yet) rather than being treated as hours overdue.
     */
    private function withinDeptimeWindow(?string $deptime, Carbon $now): bool
    {
        if (empty($deptime) || $deptime === '0000') {
            return false;
        }

        $deptime = str_pad((string) $deptime, 4, '0', STR_PAD_LEFT);

        if (! preg_match('/^\d{4}$/', $deptime)) {
            return false;
        }

        $hours = (int) substr($deptime, 0, 2);
        $minutes = (int) substr($deptime, 2, 2);

        if ($hours > 23 || $minutes > 59) {
            return false;
        }

        $filed = $now->copy()->setTime($hours, $minutes, 0);

        if ($filed->lt($now->copy()->subHours(6))) {
            $filed->addDay();
        }

        return $now->greaterThanOrEqualTo($filed->copy()->subMinutes(config('passengers.boarding_lock_minutes_before_deptime')));
    }

    /**
     * Hook 2 - a session has just landed. Logs the completed leg for every
     * boarded passenger and advances them: onward to 'waiting' at the new
     * airport, or 'completed' (and their name released) if this was their
     * final destination.
     *
     * origin_icao is rolled forward to the new airport alongside
     * current_icao (kept equal) whenever the passenger isn't yet home - it
     * tracks "where this leg of the journey is being planned from", not a
     * permanently fixed trip-start, matching how the connection decision
     * itself resets fresh at every interim stop (see decideGroup).
     * This is also what keeps handleDisconnect's "return to origin" correct:
     * a mid-journey disconnect sends the passenger back to their last stable
     * stop, not all the way back to where their whole journey began. The
     * true original departure point remains fully recoverable from the
     * first passenger_flight_history row.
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
                'expires_at' => $expiresAt,
            ]);

        }
    }

    /**
     * Hook 3 - a session has been pruned as disconnected (never landed), or
     * its landing couldn't be recorded as a flight (same airport, or faster
     * than any aircraft). Boarded passengers return to their origin airport,
     * per README's documented disconnect behaviour, and re-enter the waiting
     * pool.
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
            'expires_at' => $now->copy()->addDays(config('passengers.expiry_days')),
        ]);

        PassengerEvent::record($ids, PassengerEvent::RETURNED, null, $why ?? "{$session->callsign} disconnected before landing, so back on the ground where they boarded.");
    }

    /**
     * Safety net: any 'boarded' passenger whose flight session no longer
     * exists can never be resolved by handleLegCompleted or handleDisconnect
     * (both key on a live session id), and ExpireStrandedPassengers only
     * looks at 'waiting' passengers - so without this they'd sit 'boarded'
     * forever, counted against the global cap and their origin's headroom.
     * Treated exactly like a disconnect: back to origin, waiting.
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
            'expires_at' => $now->copy()->addDays(config('passengers.expiry_days')),
        ]);

        PassengerEvent::record($ids, PassengerEvent::RETURNED, null, 'Their flight was no longer being tracked, so back on the ground where they boarded.');

        return $ids->count();
    }
}
