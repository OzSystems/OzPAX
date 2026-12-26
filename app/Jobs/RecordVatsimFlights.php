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
use App\Services\AirlabsClient;
use App\Services\FirBoundaries;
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

    public $timeout = 60;

    public $tries = 1;

    // Below this groundspeed a session is considered on the ground.
    private const AIRBORNE_GROUNDSPEED_KT = 80;

    // Below this groundspeed, close to the arrival field, a session is landed.
    private const LANDED_GROUNDSPEED_KT = 40;

    // How close counts as "at" an airport, for landings and for being parked at the departure.
    private const AIRPORT_PROXIMITY_RADIUS_NM = 3;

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
        AirlabsClient $airlabsClient,
        FirBoundaries $firBoundaries,
        PassengerBoardingEngine $boardingEngine,
        AircraftEnginesDatabaseClient $aircraftDb
    ): void {
        $pilots = $vatsimClient->getPilots();
        Cache::put(self::LAST_RUN_KEY, now()->toIso8601String(), 86400);

        $vatpacIcaos = Airport::where('is_vatpac', true)->pluck('icao')->flip();
        $airportRecords = Airport::all(['icao', 'lat', 'lon', 'altitude', 'altitude_checked_at'])
            ->keyBy('icao')
            ->map(fn (Airport $a) => [
                'lat' => (float) $a->lat,
                'lon' => (float) $a->lon,
                'altitude' => $a->altitude,
                'altitude_checked_at' => $a->altitude_checked_at,
            ])
            ->toArray();

        // So each unknown airport or aircraft type is looked up once per run.
        $resolvedThisRun = [];
        $knownAircraftTypes = AircraftType::pluck('icao_type')->flip()->all();

        $router = new InternationalDestinationRouter;

        $now = Carbon::now('UTC');

        $firstError = null;

        foreach ($pilots as $pilot) {
            // One pilot who can't be read must not leave everyone after them where they were
            try {
                $this->processPilot($pilot, $vatpacIcaos, $airportRecords, $router, $resolvedThisRun, $knownAircraftTypes, $airlabsClient, $firBoundaries, $boardingEngine, $aircraftDb, $now);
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

        $this->pruneDisconnected($boardingEngine, $now);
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
        array &$airportRecords,
        InternationalDestinationRouter $router,
        array &$resolvedThisRun,
        array &$knownAircraftTypes,
        AirlabsClient $airlabsClient,
        FirBoundaries $firBoundaries,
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

        $this->resolveAirport($dep, $airportRecords, $resolvedThisRun, $airlabsClient, $firBoundaries);
        $this->resolveAirport($arr, $airportRecords, $resolvedThisRun, $airlabsClient, $firBoundaries);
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

        $wasAirborne = $session->status === 'airborne';
        $wasOnGround = $session->exists && $session->status === 'on_ground';
        $groundspeed = (int) ($pilot->groundspeed ?? 0);
        $isAirborneNow = $groundspeed >= self::AIRBORNE_GROUNDSPEED_KT;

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
            // Only flights we watched from takeoff to landing are recorded.
            if ($session->departed_at !== null) {
                $this->recordCompletedFlight($session, $now, $router, $airportRecords, $boardingEngine, $divertedTo);
            }

            if ($session->exists) {
                $session->delete();
            }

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
            }
        }
    }

    /**
     * The nearest VATPAC airport within landing distance, for diversions.
     *
     * @param  array<string, array{lat: float, lon: float, altitude: ?int, altitude_checked_at: ?Carbon}>  $airportRecords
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

    // How long before asking Airlabs again about an airport it had no altitude for.
    private const ALTITUDE_RETRY_AFTER_DAYS = 30;

    /**
     * Fills in an unknown airport, or a known one's missing elevation, from
     * Airlabs. A known airport's VATSpy classification is never changed; a
     * new one's FIR comes from the boundaries.
     *
     * @param  array<string, array{lat: float, lon: float, altitude: ?int, altitude_checked_at: ?Carbon}>  $airportRecords
     * @param  array<string, true>  $resolvedThisRun
     */
    private function resolveAirport(?string $icao, array &$airportRecords, array &$resolvedThisRun, AirlabsClient $airlabsClient, FirBoundaries $firBoundaries): void
    {
        if ($icao === null || isset($resolvedThisRun[$icao]) || ! $airlabsClient->hasApiKey()) {
            return;
        }

        $existing = $airportRecords[$icao] ?? null;

        if ($existing !== null && ($existing['altitude'] !== null || $this->checkedRecently($existing['altitude_checked_at']))) {
            return;
        }

        $resolvedThisRun[$icao] = true;
        $checkedAt = Carbon::now('UTC');

        $data = $airlabsClient->connectData($icao);

        if (! $data) {
            // Stamp the attempt so it isn't retried every poll.
            if ($existing !== null) {
                Airport::where('icao', $icao)->update(['altitude_checked_at' => $checkedAt]);
                $airportRecords[$icao]['altitude_checked_at'] = $checkedAt;
            } else {
                Airport::create([
                    'icao' => $icao,
                    'name' => $icao,
                    'lat' => 0,
                    'lon' => 0,
                    'is_vatpac' => false,
                    'is_pseudo' => false,
                    'altitude_checked_at' => $checkedAt,
                ]);

                $airportRecords[$icao] = ['lat' => 0.0, 'lon' => 0.0, 'altitude' => null, 'altitude_checked_at' => $checkedAt];
            }

            return;
        }

        $attributes = array_filter([
            'name' => $data['name'] ?? null,
            'iata' => $data['iata_code'] ?? null,
            'lat' => isset($data['lat']) ? (float) $data['lat'] : null,
            'lon' => isset($data['lng']) ? (float) $data['lng'] : null,
            'altitude' => isset($data['alt']) ? (int) round((float) $data['alt']) : null,
        ], fn ($value) => $value !== null);
        $attributes['altitude_checked_at'] = $checkedAt;

        if ($existing !== null) {
            Airport::where('icao', $icao)->update($attributes);
        } else {
            $fir = isset($attributes['lat'], $attributes['lon'])
                ? $firBoundaries->findVatpacFir($attributes['lat'], $attributes['lon'])
                : null;

            Airport::create(array_merge([
                'icao' => $icao,
                'name' => $icao,
                'lat' => 0,
                'lon' => 0,
                'fir_code' => $fir,
                'is_vatpac' => $fir !== null,
                'is_pseudo' => false,
            ], $attributes));
        }

        $airport = Airport::where('icao', $icao)->first(['lat', 'lon', 'altitude', 'altitude_checked_at']);

        $airportRecords[$icao] = [
            'lat' => (float) $airport->lat,
            'lon' => (float) $airport->lon,
            'altitude' => $airport->altitude,
            'altitude_checked_at' => $airport->altitude_checked_at,
        ];
    }

    private function checkedRecently(?Carbon $checkedAt): bool
    {
        return $checkedAt !== null && $checkedAt->gt(Carbon::now('UTC')->subDays(self::ALTITUDE_RETRY_AFTER_DAYS));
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

        $ids = Passenger::where('boarded_flight_session_id', $dropped->id)->pluck('id');
        Passenger::whereIn('id', $ids)->update(['boarded_flight_session_id' => $session->id]);
        BoardingDecision::where('flight_session_id', $dropped->id)->update(['flight_session_id' => $session->id]);

        $away = max(1, (int) round($dropped->last_seen_at->diffInSeconds($now) / 60));
        PassengerEvent::record($ids, PassengerEvent::RECONNECTED, null, "{$session->callsign} reconnected after about {$away} min off the network, so they stayed on board.");

        $dropped->delete();

        Log::info("RecordVatsimFlights: {$session->callsign} reconnected after about {$away} min - carried on the flight with {$ids->count()} passenger(s).");
    }

    private function pruneDisconnected(PassengerBoardingEngine $boardingEngine, Carbon $now): void
    {
        // Off the network for longer than the grace period: the flight is over (see takeOverDroppedSession)
        $stale = FlightSession::where('last_seen_at', '<', $now->copy()->subMinutes(config('passengers.reconnect_grace_minutes')))->get();

        foreach ($stale as $session) {
            $boardingEngine->handleDisconnect($session);
            $session->delete();
        }
    }

    /**
     * @param  array<string, array{lat: float, lon: float, altitude: ?int, altitude_checked_at: ?Carbon}>  $airportRecords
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
