<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\InternationalDestination;
use App\Support\GreatCircle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The direct trips a VATSIM event gets passengers for, worked out in this order:
 *
 * - Routes listed: exactly those, in the direction listed (one way if only one way is listed).
 * - 2 to events.max_all_pairs_airports airports: every direction between every pair.
 * - More airports than that: to and from the busiest of them only.
 * - 1 airport: out along its busiest routes and in along the busiest routes into it (events.single_airport_routes
 *   each way, flown at least min_direct_flights times in 8 weeks).
 *
 * Passengers only start at VATPAC airports; an overseas airport is a destination only, rerouted to its international
 * destination as flights are. Pairs closer than min_itinerary_distance_nm, and excluded aerodrome types, are dropped.
 * No flight history is needed, except to find a one-airport event's routes: the event is the evidence flights will run.
 */
class EventTrips
{
    /** @var Collection<string, Airport>|null */
    private ?Collection $airports = null;

    /** @var array<string, int>|null */
    private ?array $international = null;

    public function __construct(
        private readonly TrafficGraphService $graph,
        private readonly InternationalDestinationRouter $router,
    ) {}

    /**
     * @param  array<int, string>  $icaos  the event's airports
     * @param  array<int, array{departure?: ?string, arrival?: ?string, route?: ?string}>  $routes  as listed
     * @return array<int, array{dep: string, arr: string, route: ?string, target: int}>
     */
    public function for(array $icaos, array $routes, Carbon $start, Carbon $end): array
    {
        $pairs = [];

        $listed = array_values(array_filter($routes, fn ($r) => ! empty($r['departure']) && ! empty($r['arrival'])));
        $icaos = array_values(array_unique(array_filter(array_map(fn ($i) => strtoupper(trim((string) $i)), $icaos))));

        if ($listed !== []) {
            foreach ($listed as $r) {
                $pairs[] = [strtoupper($r['departure']), strtoupper($r['arrival']), $r['route'] ?? null];
            }
        } elseif (count($icaos) === 1) {
            $pairs = $this->singleAirportPairs($icaos[0]);
        } elseif (count($icaos) > (int) config('passengers.events.max_all_pairs_airports')) {
            $hub = collect($icaos)->sortByDesc(fn ($icao) => (int) $this->airport($icao)?->movements_8w)->first();

            foreach ($icaos as $icao) {
                if ($icao !== $hub) {
                    $pairs[] = [$hub, $icao, null];
                    $pairs[] = [$icao, $hub, null];
                }
            }
        } else {
            foreach ($icaos as $a) {
                foreach ($icaos as $b) {
                    if ($a !== $b) {
                        $pairs[] = [$a, $b, null];
                    }
                }
            }
        }

        $trips = [];

        foreach ($pairs as [$dep, $arr, $route]) {
            $dep = $this->reroute($dep);
            $arr = $this->reroute($arr);

            if ($dep === null || $arr === null || isset($trips["{$dep}|{$arr}"]) || ! $this->usable($dep, $arr)) {
                continue;
            }

            $trips["{$dep}|{$arr}"] = [
                'dep' => $dep,
                'arr' => $arr,
                'route' => $route !== null ? mb_substr(trim($route), 0, 500) : null,
                'target' => $this->target($dep, $arr, $start, $end),
            ];
        }

        return array_values($trips);
    }

    /** Passengers for one trip: by the quieter airport's tier, scaled by the event's length (half to double a 3-hour event). */
    public function target(string $dep, string $arr, Carbon $start, Carbon $end): int
    {
        $targets = config('passengers.events.trip_target_by_tier');
        $quieter = max($this->airport($dep)?->tier ?? 5, $this->airport($arr)?->tier ?? 5);
        $scale = max(0.5, min(2.0, $start->diffInMinutes($end, true) / 180));

        return (int) round(($targets[$quieter] ?? end($targets)) * $scale);
    }

    /** @return array<int, array{0: string, 1: string, 2: null}> */
    private function singleAirportPairs(string $icao): array
    {
        $icao = $this->reroute($icao) ?? $icao;
        $edges = $this->graph->edgeWeights();
        $minFlights = (int) config('passengers.min_direct_flights');
        $limit = (int) config('passengers.events.single_airport_routes');

        $out = collect($edges[$icao] ?? [])->filter(fn ($n) => $n >= $minFlights)->sortDesc()->keys()->map(fn ($k) => (string) $k);
        $in = collect($edges)->map(fn ($to) => (int) ($to[$icao] ?? 0))->filter(fn ($n) => $n >= $minFlights)->sortDesc()->keys()->map(fn ($k) => (string) $k);

        $pairs = [];

        foreach ($out->filter(fn ($to) => $this->usable($icao, $to))->take($limit) as $to) {
            $pairs[] = [$icao, $to, null];
        }

        foreach ($in->filter(fn ($from) => $this->usable($from, $icao))->take($limit) as $from) {
            $pairs[] = [$from, $icao, null];
        }

        return $pairs;
    }

    /** A trip passengers can be made for: from a VATPAC airport, both ends known, far enough apart. */
    private function usable(string $dep, string $arr): bool
    {
        $from = $this->airport($dep);
        $to = $this->airport($arr);

        if ($dep === $arr || $from === null || $to === null || isset($this->international()[$dep]) || ! $this->router->isVatpac($dep)) {
            return false;
        }

        if ($this->excluded($from) || $this->excluded($to) || ((float) $from->lat === 0.0 && (float) $from->lon === 0.0) || ((float) $to->lat === 0.0 && (float) $to->lon === 0.0)) {
            return false;
        }

        return GreatCircle::distanceNm((float) $from->lat, (float) $from->lon, (float) $to->lat, (float) $to->lon) >= (float) config('passengers.min_itinerary_distance_nm');
    }

    private function reroute(string $icao): ?string
    {
        $airport = $this->airport($icao);

        if ($airport === null) {
            return null;
        }

        return $this->router->reroute($icao, [$icao => ['lat' => (float) $airport->lat, 'lon' => (float) $airport->lon]]);
    }

    private function excluded(Airport $airport): bool
    {
        $name = mb_strtolower((string) $airport->name);

        foreach (config('passengers.excluded_aerodrome_name_patterns') as $pattern) {
            if (str_contains($name, mb_strtolower($pattern))) {
                return true;
            }
        }

        return false;
    }

    private function airport(string $icao): ?Airport
    {
        $this->airports ??= Airport::whereNotNull('icao')->get(['icao', 'name', 'lat', 'lon', 'tier', 'movements_8w', 'is_vatpac'])->keyBy('icao');

        return $this->airports->get($icao);
    }

    /** @return array<string, int> */
    private function international(): array
    {
        return $this->international ??= InternationalDestination::pluck('icao')->flip()->all();
    }
}
