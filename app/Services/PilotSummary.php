<?php

namespace App\Services;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One pilot's month and year so far, for the OzSystems bot's /stats (/api/v1/pilot-stats). Counted as PilotStats
 * does for /my-stats: a flight is a landed one, by when it landed (UTC), and a passenger moved is one passenger
 * carried on one flight.
 */
class PilotSummary
{
    public function __construct(private int $cid, private CarbonImmutable $now) {}

    public function build(): array
    {
        $month = $this->now->startOfMonth();
        $year = Flight::where('cid', $this->cid)
            ->where('landed_at', '>=', $this->now->startOfYear())->where('landed_at', '<=', $this->now)
            ->withCount('passengerLegs as pax')
            ->get(['id', 'dep', 'arr', 'aircraft_icao', 'landed_at']);

        return [
            'month' => $this->period($year->filter(fn (Flight $f) => $f->landed_at->gte($month))),
            'year' => $this->period($year),
        ];
    }

    private function period(Collection $flights): array
    {
        $route = $this->top($flights, fn (Flight $f) => $f->dep.'-'.$f->arr);
        $dep = $this->top($flights, fn (Flight $f) => $f->dep);
        $arr = $this->top($flights, fn (Flight $f) => $f->arr);
        $type = $this->top($flights->filter(fn (Flight $f) => filled($f->aircraft_icao)), fn (Flight $f) => $f->aircraft_icao);

        $names = Airport::whereIn('icao', array_filter([$dep?->first()->dep, $arr?->first()->arr]))->pluck('name', 'icao');
        $airport = fn (?Collection $group, string $end) => $group === null ? null
            : ['icao' => $group->first()->{$end}, 'name' => $names[$group->first()->{$end}] ?? null, 'flights' => $group->count()];

        return [
            'flights' => $flights->count(),
            'passengers' => (int) $flights->sum('pax'),
            'top_route' => $route === null ? null
                : ['dep' => $route->first()->dep, 'arr' => $route->first()->arr, 'flights' => $route->count()],
            'top_departure' => $airport($dep, 'dep'),
            'top_arrival' => $airport($arr, 'arr'),
            'top_aircraft' => $type === null ? null : [
                'icao' => $type->first()->aircraft_icao,
                'name' => AircraftType::where('icao_type', $type->first()->aircraft_icao)->value('name'),
                'flights' => $type->count(),
            ],
        ];
    }

    /** The biggest group of flights: the most flown, then the most passengers. Null with no flights. */
    private function top(Collection $flights, callable $by): ?Collection
    {
        return $flights->groupBy($by)->sortByDesc(fn (Collection $g) => [$g->count(), $g->sum('pax')])->first();
    }
}
