<?php

namespace App\Jobs;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Services\AircraftEnginesDatabaseClient;
use App\Services\InternationalDestinationRouter;
use App\Services\PassengerBoardingEngine;
use App\Services\VatsimClient;
use App\Support\GreatCircle;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecordVatsimFlights implements ShouldQueue
{
    use Queueable;

    /** When the VATSIM feed was last read - the console activity page's heartbeat for the scheduler and queue. */
    public const LAST_RUN_KEY = 'record-vatsim-flights:last-run';

    /** The last poll that got through everyone: when it was, and when its positions are from (FlightSession::onNetwork, the live map). */
    public const LAST_POLL_KEY = 'record-vatsim-flights:last-poll';

    /** When each flight still boarding will board if it hasn't moved by then, as of the last poll: session id => ISO time. */
    public const BOARDING_TIMES_KEY = 'record-vatsim-flights:boarding-times';

    /** @var array<int, string> */
    private array $boardingTimes = [];

    public $timeout = 60;

    public $tries = 1;

    // Below this groundspeed a session is considered on the ground.
    private const AIRBORNE_GROUNDSPEED_KT = 80;

    // Below this groundspeed, close to the arrival field, a session is landed.
    private const LANDED_GROUNDSPEED_KT = 40;

    // How close counts as "at" an airport, for landings and for being parked at the departure.
    public const AIRPORT_PROXIMITY_RADIUS_NM = 3;

    // No flight averages more than this airport to airport (an airliner in a
    // strong jetstream is around 650). Anything faster is not one flight
    // seen from takeoff to landing, so it is not recorded.
    public const MAX_AVERAGE_GROUNDSPEED_KT = 750;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('record-vatsim-flights'))->dontRelease()->expireAfter(120)];
    }

    public function handle(
        VatsimClient $vatsimClient,
        PassengerBoardingEngine $boardingEngine,
        AircraftEnginesDatabaseClient $aircraftDb
    ): void {
        $pilots = $vatsimClient->getPilots();
        Cache::put(self::LAST_RUN_KEY, now()->toIso8601String(), 86400);

        $vatpacIcaos = Airport::where('is_vatpac', true)->pluck('icao')->flip();
        $airportRecords = Airport::all(['icao', 'lat', 'lon'])
            ->keyBy('icao')
            ->map(fn (Airport $a) => [
                'lat' => (float) $a->lat,
                'lon' => (float) $a->lon,
            ])
            ->toArray();

        // So each unknown aircraft type is looked up once per run.
        $knownAircraftTypes = AircraftType::pluck('icao_type')->flip()->all();

        $router = new InternationalDestinationRouter;

        $now = Carbon::now('UTC');

        $firstError = null;

        foreach ($pilots as $pilot) {
            // One pilot who can't be read must not leave everyone after them where they were
            try {
                $this->processPilot($pilot, $vatpacIcaos, $airportRecords, $router, $knownAircraftTypes, $boardingEngine, $aircraftDb, $now);
            } catch (Throwable $e) {
                $firstError ??= $e;
                $callsign = $pilot->callsign ?? 'unknown';
                if (Cache::add("record-vatsim-flights:failed:{$callsign}", true, now()->addHour())) {
                    Log::error("RecordVatsimFlights: could not record {$callsign}: {$e->getMessage()}", ['exception' => $e]);
                }
            }
        }

        // Nobody could be recorded: not one pilot's fault, and not an empty network
        if ($firstError !== null && FlightSession::where('last_seen_at', '>=', $now->toDateTimeString())->doesntExist()) {
            throw $firstError;
        }

        Cache::forever(self::LAST_POLL_KEY, [
            'at' => $now->toDateTimeString(),
            'positions_at' => $this->positionsFrom($pilots, $now),
        ]);

        Cache::put(self::BOARDING_TIMES_KEY, $this->boardingTimes, now()->addMinutes(10));

        $this->pruneDisconnected($boardingEngine, $router, $airportRecords, $now);
    }

    /**
     * Where the flight was going before its destination changed in the air; null if it hasn't, or it changed back.
     * After parking it stays until the pilot refiles or takes off again. A new departure too is their next flight
     * filed early, not a diversion.
     */
    private function divertedFrom(FlightSession $session, ?string $dep, ?string $arr, bool $isAirborneNow): ?string
    {
        $refiled = $session->exists && ($session->dep !== $dep || $session->arr !== $arr);

        if ($session->status !== 'airborne') {
            return $refiled || $isAirborneNow ? null : $session->diverted_from;
        }

        if (! $refiled || $arr === null) {
            return $session->diverted_from;
        }

        $original = $session->diverted_from ?? $session->arr;

        return $session->dep !== $dep || $original === $arr ? null : $original;
    }

    /** Whether a landed aircraft has stood still long enough for its passengers to get off. */
    private function hasParked(FlightSession $session, Carbon $now): bool
    {
        // A few seconds' grace, as polls aren't exactly a minute apart
        return $session->stationary_since !== null && $session->stationary_since->lte(
            $now->copy()->subMinutes((int) config('passengers.deboard_after_stationary_minutes'))->addSeconds(10)
        );
    }

    /**
     * Ends a landed flight: it's recorded as of touchdown, and its passengers get off.
     *
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     */
    private function completeLandedFlight(FlightSession $session, InternationalDestinationRouter $router, array $airportRecords, PassengerBoardingEngine $boardingEngine): void
    {
        // Only flights we watched from takeoff to landing are recorded.
        if ($session->departed_at !== null) {
            $this->recordCompletedFlight($session, $session->landed_at, $router, $airportRecords, $boardingEngine,
                $session->landed_icao !== $session->arr ? $session->landed_icao : null);
        }

        $session->delete();
    }

    /** The session a pilot carries on with after a flight: parked, with the plan filed now. */
    private function parkedAfter(FlightSession $landed, ?string $dep, ?string $arr, bool $atDeparture): FlightSession
    {
        $refiled = $landed->dep !== $dep || $landed->arr !== $arr;

        $parked = $landed->replicate(['departed_at', 'landed_at', 'landed_icao', 'stationary_since', 'boarding_locked_at'])->forceFill([
            'dep' => $dep,
            'arr' => $arr,
            'connected_on_ground' => $atDeparture,
            'diverted_from' => $refiled ? null : $landed->diverted_from,
        ]);
        $parked->save();

        return $parked;
    }

    /** When VATSIM last heard from anyone in this feed, which is when the feed is from: a unix time. */
    private function positionsFrom(array $pilots, Carbon $now): int
    {
        $latest = max([0, ...array_map(fn ($pilot) => (int) strtotime($pilot->last_updated ?? ''), $pilots)]);

        return $latest > 0 ? min($latest, $now->getTimestamp()) : $now->getTimestamp();
    }

    private function processPilot(
        object $pilot,
        $vatpacIcaos,
        array $airportRecords,
        InternationalDestinationRouter $router,
        array &$knownAircraftTypes,
        PassengerBoardingEngine $boardingEngine,
        AircraftEnginesDatabaseClient $aircraftDb,
        Carbon $now
    ): void {
        $plan = $pilot->flight_plan ?? null;

        if ($plan === null) {
            return;
        }

        $dep = $this->normaliseIcao($plan->departure ?? null);
        $arr = $this->normaliseIcao($plan->arrival ?? null);

        $relevant = ($dep !== null && isset($vatpacIcaos[$dep])) || ($arr !== null && isset($vatpacIcaos[$arr]));

        if (! $relevant) {
            return;
        }

        $this->resolveAircraftType($plan->aircraft_short ?? null, $knownAircraftTypes, $aircraftDb);

        $logonTime = Carbon::parse($pilot->logon_time)->utc();

        $session = FlightSession::firstOrNew([
            'cid' => $pilot->cid,
            'callsign' => $pilot->callsign,
            'logon_time' => $logonTime,
        ]);

        // A reconnect has a new logon_time, so a new session: carry on the dropped one's flight.
        if (! $session->exists) {
            $this->takeOverDroppedSession($session, $dep, $arr, $now);
        }

        $groundspeed = (int) ($pilot->groundspeed ?? 0);
        $isAirborneNow = $groundspeed >= self::AIRBORNE_GROUNDSPEED_KT;

        if ($session->landed_at !== null) {
            $session->fill([
                'lat' => $pilot->latitude ?? null,
                'lon' => $pilot->longitude ?? null,
                'altitude' => $pilot->altitude ?? null,
                'groundspeed' => $groundspeed,
                'heading' => $pilot->heading ?? null,
                'last_seen_at' => $now,
                'stationary_since' => $groundspeed <= config('passengers.taxi_groundspeed_kt') ? ($session->stationary_since ?? $now) : null,
            ]);

            // Still taxiing in. The plan is left as flown, as they may already have filed their next one.
            if (! $isAirborneNow && ! $this->hasParked($session, $now)) {
                $session->save();

                return;
            }

            // Parked, or off again without parking: that flight is over, and they carry on from here
            $this->completeLandedFlight($session, $router, $airportRecords, $boardingEngine);
            $session = $this->parkedAfter($session, $dep, $arr, $this->isAtAirport($pilot, $dep, $airportRecords));
        }

        $wasAirborne = $session->status === 'airborne';
        $wasOnGround = $session->exists && $session->status === 'on_ground';

        $divertedFrom = $this->divertedFrom($session, $dep, $arr, $isAirborneNow);
        if ($session->diverted_from !== $divertedFrom) {
            $session->diverted_from = $divertedFrom;
        }

        $session->dep = $dep;
        $session->arr = $arr;
        $session->aircraft_icao = $plan->aircraft_short ?? null;
        $session->lat = $pilot->latitude ?? null;
        $session->lon = $pilot->longitude ?? null;
        $session->altitude = $pilot->altitude ?? null;
        $session->groundspeed = $groundspeed;
        $session->heading = $pilot->heading ?? null;
        $session->relevant = true;
        $session->last_seen_at = $now;

        if ($wasOnGround && $isAirborneNow) {
            // A departure we watched, counted only at the filed departure field:
            // after landing, the old plan stays filed, and circuits there would
            // otherwise record dep -> arr again and again.
            $session->status = 'airborne';
            if (! $this->hasKnownPosition($dep, $airportRecords) || $this->isAtAirport($pilot, $dep, $airportRecords)) {
                $session->departed_at = $now;
            }
        } elseif (! $session->exists) {
            // First sighting. Already airborne means we never saw the departure.
            $session->status = $isAirborneNow ? 'airborne' : 'on_ground';
            $session->connected_on_ground = ! $isAirborneNow && $this->isAtAirport($pilot, $dep, $airportRecords);
        } elseif ($session->status === 'on_ground' && ! $session->connected_on_ground && ! $isAirborneNow && $session->boarding_locked_at === null) {
            // After a landing the next session starts with the old plan filed,
            // so connected_on_ground starts false. Once they refile from this
            // field they're parked at their departure and can board.
            $session->connected_on_ground = $this->isAtAirport($pilot, $dep, $airportRecords);
        }

        $landed = false;
        $divertedTo = null;

        if ($wasAirborne && ! $isAirborneNow && $groundspeed <= self::LANDED_GROUNDSPEED_KT) {
            if ($arr !== null && isset($airportRecords[$arr])) {
                $distance = GreatCircle::distanceNm(
                    (float) $pilot->latitude,
                    (float) $pilot->longitude,
                    $airportRecords[$arr]['lat'],
                    $airportRecords[$arr]['lon']
                );

                if ($distance <= self::AIRPORT_PROXIMITY_RADIUS_NM) {
                    $landed = true;
                }
            }

            // Stopped away from the filed arrival: a diversion if it's at another airport.
            if (! $landed) {
                $divertedTo = $this->findNearbyAirport((float) $pilot->latitude, (float) $pilot->longitude, $airportRecords, $vatpacIcaos);
                $landed = $divertedTo !== null;
            }
        }

        if ($landed) {
            // Down, but everyone stays on board until it has parked (see hasParked)
            $session->status = 'on_ground';
            $session->landed_at = $now;
            $session->landed_icao = $divertedTo ?? $arr;
            $session->stationary_since = $groundspeed <= config('passengers.taxi_groundspeed_kt') ? $now : null;
            // Nobody boards a flight that has just landed, even if its own departure was missed
            $session->boarding_locked_at ??= $now;
            // Landing back at the departure without refiling isn't a diversion: they can board and go again
            $session->diverted_from = match ($divertedTo) {
                null => $session->diverted_from,
                $dep => null,
                default => $session->diverted_from ?? $arr,
            };
            $session->save();

            return;
        }

        // Saved first so a new session has an id to board passengers onto.
        $session->save();

        // Boarding needs a dep and arr, a session first seen parked at its
        // departure (never one picked up mid-air), and to still be on the
        // ground: a taxi missed between two polls leaves with no manifest.
        if ($session->boarding_locked_at === null && $session->connected_on_ground && ! $isAirborneNow && $dep !== null && $arr !== null) {
            $reroutedDep = $router->reroute($dep, $airportRecords);
            $reroutedArr = $router->reroute($arr, $airportRecords);

            if ($reroutedDep === null || $reroutedArr === null) {
                return;
            }

            $locked = $boardingEngine->maybeLockBoarding(
                $session,
                $plan,
                $groundspeed,
                $reroutedDep,
                $reroutedArr,
                $router,
                $airportRecords,
                $now
            );

            if ($locked) {
                $session->boarding_locked_at = $now;
                $session->save();
            } elseif (($boards = $boardingEngine->boardingTime($plan->deptime ?? null, $now)) !== null) {
                $this->boardingTimes[$session->id] = $boards->toIso8601String();
            }
        }
    }

    /**
     * The nearest VATPAC airport within landing distance, for diversions.
     *
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     * @param  Collection<string, int>  $vatpacIcaos
     */
    private function findNearbyAirport(float $lat, float $lon, array $airportRecords, $vatpacIcaos): ?string
    {
        $nearestIcao = null;
        $nearestDistance = null;

        foreach ($vatpacIcaos as $icao => $_) {
            $record = $airportRecords[$icao] ?? null;

            if ($record === null) {
                continue;
            }

            $distance = GreatCircle::distanceNm($lat, $lon, $record['lat'], $record['lon']);

            if ($distance <= self::AIRPORT_PROXIMITY_RADIUS_NM && ($nearestDistance === null || $distance < $nearestDistance)) {
                $nearestDistance = $distance;
                $nearestIcao = $icao;
            }
        }

        return $nearestIcao;
    }

    /**
     * Adds an aircraft type the first time it's filed. Seats come from the
     * curated TYPICAL_MAX_PAX list first; the engines database gives exit-limit
     * maximums, so it's only a fallback. An unknown type is still recorded,
     * with max_pax null, so it isn't looked up again.
     *
     * @param  array<string, true>  $knownAircraftTypes
     */
    private function resolveAircraftType(?string $icaoType, array &$knownAircraftTypes, AircraftEnginesDatabaseClient $aircraftDb): void
    {
        if ($icaoType === null || isset($knownAircraftTypes[$icaoType])) {
            return;
        }

        $knownAircraftTypes[$icaoType] = true;

        $curated = AircraftType::TYPICAL_MAX_PAX[$icaoType] ?? null;
        $maxSeats = $curated['max_pax'] ?? $aircraftDb->maxSeatsFor($icaoType);

        AircraftType::firstOrCreate(
            ['icao_type' => $icaoType],
            ['name' => $curated['name'] ?? $icaoType, 'max_pax' => $maxSeats, 'is_estimate' => $maxSeats === null]
        );
    }

    /**
     * $divertedTo is the VATPAC airport actually landed at, used as arr;
     * original_arr keeps what was filed.
     */
    private function recordCompletedFlight(
        FlightSession $session,
        Carbon $landedAt,
        InternationalDestinationRouter $router,
        array $airportRecords,
        PassengerBoardingEngine $boardingEngine,
        ?string $divertedTo = null
    ): void {
        $dep = $router->reroute($session->dep, $airportRecords);
        $arr = $divertedTo ?? $router->reroute($session->arr, $airportRecords);

        if ($dep !== null && $dep === $arr) {
            // Circuits aren't a route. A return to the departure field can
            // have passengers on board, so put them back on the ground.
            $boardingEngine->handleDisconnect($session, "{$session->callsign} landed back at {$dep}, so back on the ground there.");

            Log::info("RecordVatsimFlights: skipped {$session->callsign} - departure and arrival are the same airport ({$dep})");

            return;
        }

        // A flight that would have averaged faster than any aircraft can was not
        // one flight from dep to arr (a session that took off somewhere other
        // than dep). Put anyone on board back down, as for a same-airport flight.
        $speed = $this->averageGroundspeed($dep, $arr, $session->departed_at, $landedAt, $airportRecords);
        if ($speed !== null && $speed > self::MAX_AVERAGE_GROUNDSPEED_KT) {
            $boardingEngine->handleDisconnect($session, "{$session->callsign} could not have flown {$dep}–{$arr} in that time, so the flight was not counted - back on the ground where they boarded.");

            Log::info("RecordVatsimFlights: skipped {$session->callsign} ({$dep} -> {$arr}) - averaged ".round($speed).' kt');

            return;
        }

        // Keyed on departed_at, not logon_time: several legs can share one connection.
        $flight = Flight::firstOrCreate(
            [
                'cid' => $session->cid,
                'callsign' => $session->callsign,
                'departed_at' => $session->departed_at,
            ],
            [
                'dep' => $dep,
                'arr' => $arr,
                'original_dep' => $session->dep,
                'original_arr' => $session->arr,
                'aircraft_icao' => $session->aircraft_icao,
                'logon_time' => $session->logon_time,
                'connected_on_ground' => $session->connected_on_ground,
                'landed_at' => $landedAt,
            ]
        );

        $boardingEngine->handleLegCompleted($session, $flight);

        $note = $divertedTo !== null ? " [diverted, filed arrival was {$session->arr}]" : '';
        Log::info("RecordVatsimFlights: recorded landed flight {$session->callsign} ({$dep} -> {$arr}){$note}");
    }

    /**
     * If the pilot dropped off within reconnect_grace_minutes with the same dep
     * and arr, the new session takes over the old one's state, passengers and
     * decisions, and the old one is deleted.
     */
    private function takeOverDroppedSession(FlightSession $session, ?string $dep, ?string $arr, Carbon $now): void
    {
        $dropped = FlightSession::where('cid', $session->cid)
            ->where('last_seen_at', '<', $now) // not in this poll: off the network
            ->where('last_seen_at', '>=', $now->copy()->subMinutes(config('passengers.reconnect_grace_minutes')))
            ->where('dep', $dep)
            ->where('arr', $arr)
            ->latest('last_seen_at')
            ->first();

        if ($dropped === null) {
            return;
        }

        $session->forceFill([
            'dep' => $dropped->dep,
            'arr' => $dropped->arr,
            'aircraft_icao' => $dropped->aircraft_icao,
            'lat' => $dropped->lat,
            'lon' => $dropped->lon,
            'status' => $dropped->status,
            'relevant' => $dropped->relevant,
            'connected_on_ground' => $dropped->connected_on_ground,
            'departed_at' => $dropped->departed_at,
            'boarding_locked_at' => $dropped->boarding_locked_at,
            'last_seen_at' => $now,
        ])->save();

        if ($dropped->diverted_from !== null || $dropped->landed_at !== null) {
            $session->update($dropped->only(['diverted_from', 'landed_at', 'landed_icao', 'stationary_since']));
        }

        $ids = Passenger::where('boarded_flight_session_id', $dropped->id)->pluck('id');
        Passenger::whereIn('id', $ids)->update(['boarded_flight_session_id' => $session->id]);
        BoardingDecision::where('flight_session_id', $dropped->id)->update(['flight_session_id' => $session->id]);

        $away = max(1, (int) round($dropped->last_seen_at->diffInSeconds($now) / 60));
        PassengerEvent::record($ids, PassengerEvent::RECONNECTED, null, "{$session->callsign} reconnected after about {$away} min off the network, so they stayed on board.");

        $dropped->delete();

        Log::info("RecordVatsimFlights: {$session->callsign} reconnected after about {$away} min - carried on the flight with {$ids->count()} passenger(s).");
    }

    /** @param  array<string, array{lat: float, lon: float}>  $airportRecords */
    private function pruneDisconnected(PassengerBoardingEngine $boardingEngine, InternationalDestinationRouter $router, array $airportRecords, Carbon $now): void
    {
        // Off the network for longer than the grace period: the flight is over (see takeOverDroppedSession)
        $stale = FlightSession::where('last_seen_at', '<', $now->copy()->subMinutes(config('passengers.reconnect_grace_minutes')))->get();

        foreach ($stale as $session) {
            // Left after landing, parked or not: they got there
            if ($session->landed_at !== null) {
                $this->completeLandedFlight($session, $router, $airportRecords, $boardingEngine);

                continue;
            }

            $boardingEngine->handleDisconnect($session);
            $session->delete();
        }
    }

    /**
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     */
    private function isAtAirport(object $pilot, ?string $icao, array $airportRecords): bool
    {
        if ($icao === null || ! isset($airportRecords[$icao]) || ! isset($pilot->latitude, $pilot->longitude)) {
            return false;
        }

        return GreatCircle::distanceNm(
            (float) $pilot->latitude,
            (float) $pilot->longitude,
            $airportRecords[$icao]['lat'],
            $airportRecords[$icao]['lon']
        ) <= self::AIRPORT_PROXIMITY_RADIUS_NM;
    }

    /** @param  array<string, array{lat: float, lon: float}>  $airportRecords */
    private function hasKnownPosition(?string $icao, array $airportRecords): bool
    {
        $record = $icao === null ? null : ($airportRecords[$icao] ?? null);

        // lat=0 AND lon=0 is the "unresolved coordinates" sentinel (see resolveAirport)
        return $record !== null && ! ((float) $record['lat'] === 0.0 && (float) $record['lon'] === 0.0);
    }

    /**
     * Airport to airport, in knots; null where either position or the times are unknown.
     *
     * @param  array<string, array{lat: float, lon: float}>  $airportRecords
     */
    private function averageGroundspeed(?string $dep, ?string $arr, ?Carbon $departedAt, Carbon $landedAt, array $airportRecords): ?float
    {
        if ($departedAt === null || ! $this->hasKnownPosition($dep, $airportRecords) || ! $this->hasKnownPosition($arr, $airportRecords)) {
            return null;
        }

        $hours = max(15, $departedAt->diffInSeconds($landedAt, true)) / 3600;
        $distance = GreatCircle::distanceNm($airportRecords[$dep]['lat'], $airportRecords[$dep]['lon'], $airportRecords[$arr]['lat'], $airportRecords[$arr]['lon']);

        return $distance / $hours;
    }

    private function normaliseIcao(?string $icao): ?string
    {
        $icao = strtoupper(trim((string) $icao));

        return $icao === '' ? null : $icao;
    }
}
