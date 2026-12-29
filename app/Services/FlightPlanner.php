<?php

namespace App\Services;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\InternationalDestination;
use App\Support\GreatCircle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Suggests the flights that would carry the most passengers waiting now, for a pilot choosing what to fly. Each
 * route is weighed by boarding's own rules (PassengerBoardingEngine::wouldBoard) as if it were the only flight
 * boarding there, so a route that suits connecting passengers counts them too. Routes beyond the aircraft's range
 * (AircraftType::RANGE_NM) are left out.
 */
class FlightPlanner
{
    /** Departure airports weighed when the pilot names none: the busiest by passengers waiting. */
    public const MAX_DEPARTURES = 25;

    public function __construct(
        private readonly PassengerBoardingEngine $engine,
        private readonly TrafficGraphService $graph,
    ) {}

    /**
     * @param  bool  $withinRange  false for a flight already filed, which is flown whatever its length
     * @return array{seats: int, aircraft: ?AircraftType, range_nm: ?int, too_far_nm: ?int, routes: array<int, array<string, mixed>>} too_far_nm: the length of the route asked for, when it's beyond the range
     */
    public function plan(?string $dep, ?string $arr, ?string $aircraft, ?int $maxNm, int $limit = 10, bool $withinRange = true): array
    {
        $type = $aircraft !== null ? AircraftType::where('icao_type', $aircraft)->first() : null;
        $seats = $type?->max_pax ?? AircraftType::FALLBACK_MAX_PAX;

        $range = $withinRange ? (AircraftType::RANGE_NM[$aircraft] ?? null) : null;
        $tooFar = null;

        $waiting = $this->waitingGroups($dep);

        $departures = $waiting->map(fn (Collection $groups) => $groups->sum('count'))->sortDesc()->keys();

        if ($arr === null) {
            $departures = $departures->take(self::MAX_DEPARTURES);
        }

        $edges = $this->graph->edgeWeights();
        $international = InternationalDestination::pluck('icao')->flip()->all();

        // Every airport a route could touch, for distances, tiers and the closer-to-destination rule
        $icaos = [];

        foreach ($departures as $from) {
            $icaos[$from] = true;

            foreach ($waiting[$from] as $group) {
                $icaos[$group['dest']] = true;
            }

            foreach ($arr !== null ? [$arr => 0] : ($edges[$from] ?? []) as $to => $flights) {
                $icaos[(string) $to] = true;
            }
        }

        $airports = Airport::whereIn('icao', array_map('strval', array_keys($icaos)))->get(['icao', 'name', 'lat', 'lon', 'tier'])->keyBy('icao');

        $routes = [];

        foreach ($departures as $from) {
            $groups = $waiting[$from];
            $arrivals = $arr !== null
                ? [$arr]
                : array_unique([...$groups->pluck('dest')->all(), ...array_map('strval', array_keys($edges[$from] ?? []))]);

            foreach ($arrivals as $to) {
                if ($to === $from) {
                    continue;
                }

                $distance = $this->distance($from, $to, $airports);

                if ($maxNm !== null && ($distance === null || $distance > $maxNm)) {
                    continue;
                }

                if ($range !== null && $distance !== null && $distance > $range) {
                    if ($dep !== null && $arr !== null) {
                        $tooFar = (int) round($distance);
                    }

                    continue;
                }

                $board = $this->engine->wouldBoard($from, $to, $groups, $airports, $international);
                $wanting = $board['direct'] + $board['connecting'];

                if ($wanting === 0 && $arr === null) {
                    continue;
                }

                // Direct passengers take their seats first, as at a real boarding lock
                $direct = min($seats, $board['direct']);

                $routes[] = [
                    'dep' => $from,
                    'arr' => $to,
                    'dep_name' => $airports->get($from)?->name,
                    'arr_name' => $airports->get($to)?->name,
                    'distance_nm' => $distance !== null ? (int) round($distance) : null,
                    'waiting' => $groups->sum('count'),
                    'wanting' => $wanting,
                    'direct' => $board['direct'],
                    'connecting' => $board['connecting'],
                    'vias' => array_slice($board['vias'], 0, 5, true),
                    'estimate' => $direct + min($seats - $direct, $board['connecting']),
                    'flown_8w' => (int) ($edges[$from][$to] ?? 0),
                ];
            }
        }

        usort($routes, fn (array $a, array $b) => [$b['estimate'], $b['wanting'], $a['distance_nm'] ?? PHP_INT_MAX] <=> [$a['estimate'], $a['wanting'], $b['distance_nm'] ?? PHP_INT_MAX]);

        return ['seats' => $seats, 'aircraft' => $type, 'range_nm' => $range, 'too_far_nm' => $tooFar, 'routes' => array_slice($routes, 0, $limit)];
    }

    /**
     * Waiting passengers who can board now, by airport, then by destination, flights already taken and whether
     * they're event passengers - boarding decides each such group as one.
     *
     * @return Collection<string, Collection<int, array{dest: string, legs: int, count: int, event: bool}>>
     */
    private function waitingGroups(?string $dep): Collection
    {
        $legs = DB::table('passenger_flight_history')->select('passenger_id', DB::raw('count(*) as legs'))->groupBy('passenger_id');

        $now = now();
        $isEvent = DB::raw('case when vatsim_event_id is null then 0 else 1 end');

        return DB::table('passengers')
            ->leftJoinSub($legs, 'h', 'h.passenger_id', '=', 'passengers.id')
            ->where('status', 'waiting')
            ->where(fn ($q) => $q->whereNull('vatsim_event_id')->orWhere(fn ($q) => $q->where('boardable_from', '<=', $now)->where('expires_at', '>', $now)))
            ->when($dep !== null, fn ($q) => $q->where('current_icao', $dep))
            ->groupBy('current_icao', 'destination_icao', DB::raw('coalesce(h.legs, 0)'), $isEvent)
            ->get(['current_icao', 'destination_icao', DB::raw('coalesce(h.legs, 0) as legs'), DB::raw('case when vatsim_event_id is null then 0 else 1 end as is_event'), DB::raw('count(*) as n')])
            ->groupBy('current_icao')
            ->map(fn (Collection $rows) => $rows->map(fn ($r) => ['dest' => $r->destination_icao, 'legs' => (int) $r->legs, 'count' => (int) $r->n, 'event' => (bool) $r->is_event])->values());
    }

    /** @param  Collection<string, Airport>  $airports */
    private function distance(string $from, string $to, Collection $airports): ?float
    {
        $a = $airports->get($from);
        $b = $airports->get($to);

        if ($a === null || $b === null || ((float) $a->lat === 0.0 && (float) $a->lon === 0.0) || ((float) $b->lat === 0.0 && (float) $b->lon === 0.0)) {
            return null;
        }

        return GreatCircle::distanceNm((float) $a->lat, (float) $a->lon, (float) $b->lat, (float) $b->lon);
    }
}
