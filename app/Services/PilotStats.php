<?php

namespace App\Services;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Support\GreatCircle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One pilot's figures for /my-stats, keyed on the VATSIM CID they signed in with.
 *
 * A "flight" is a landed Flight row (RecordVatsimFlights only writes one on landing). A passenger
 * "moved" is one passenger_flight_history row: one passenger carried on one of those flights. A
 * passenger is "delivered" when that flight landed at their final destination - destination_icao
 * never changes over a journey (only origin_icao rolls forward), so the leg's arr matching it means
 * this leg completed the trip. Everyone else on board was dropped off to connect.
 */
class PilotStats
{
    /** Routes, airports and aircraft listed. */
    private const TOP = 3;

    /** All time, one calendar year, or the last so many days. */
    public function __construct(private int $cid, private ?int $year = null, private ?int $lastDays = null) {}

    /** @return array<int, int> the years this pilot has landed flights in, newest first */
    public static function years(int $cid): array
    {
        return Flight::where('cid', $cid)->whereNotNull('landed_at')->pluck('landed_at')
            ->map(fn ($at) => $at->year)->unique()->sortDesc()->values()->all();
    }

    public function build(): array
    {
        $flights = $this->flights();
        $airports = Airport::whereIn('icao', $flights->pluck('dep')->merge($flights->pluck('arr'))->unique()->values())
            ->get(['icao', 'name', 'lat', 'lon'])->keyBy('icao');
        $capacities = AircraftType::whereIn('icao_type', $flights->pluck('aircraft_icao')->filter()->unique()->values())
            ->pluck('max_pax', 'icao_type');
        $delivered = $this->legs()->whereColumn('passenger_flight_history.arr', 'passengers.destination_icao')
            ->groupBy('passenger_flight_history.flight_id')
            ->selectRaw('passenger_flight_history.flight_id as flight_id, count(*) as delivered')
            ->pluck('delivered', 'flight_id');

        $flights->each(function (Flight $flight) use ($airports, $capacities, $delivered) {
            $dep = $airports[$flight->dep] ?? null;
            $arr = $airports[$flight->arr] ?? null;
            $flight->distance_nm = $dep && $arr ? (int) round(GreatCircle::distanceNm((float) $dep->lat, (float) $dep->lon, (float) $arr->lat, (float) $arr->lon)) : null;
            $flight->minutes = $flight->departed_at && $flight->landed_at && $flight->landed_at->gt($flight->departed_at)
                ? (int) $flight->departed_at->diffInMinutes($flight->landed_at) : null;
            // The same capacity the boarding engine used when it filled the seats
            $flight->capacity = (int) ($capacities[$flight->aircraft_icao] ?? AircraftType::FALLBACK_MAX_PAX);
            $flight->delivered = (int) ($delivered[$flight->id] ?? 0);
            $flight->load = $flight->capacity > 0 ? min(1, $flight->pax / $flight->capacity) : null;
        });

        return [
            'summary' => $this->summary($flights, $airports),
            'records' => $this->records($flights),
            'monthly' => $this->monthly($flights),
            'routes' => $this->routes($flights),
            'airports' => $this->airports($flights, $airports),
            'aircraft' => $this->aircraft($flights),
            'frequentFlyers' => $this->frequentFlyers(),
            'rank' => $this->rank(),
            'live' => $this->live(),
            'flights' => $flights,
            'airportNames' => $airports->map(fn ($a) => $a->name),
        ];
    }

    /** @return Collection<int, Flight> newest first, each with its passenger count as pax */
    private function flights(): Collection
    {
        return $this->inPeriod(Flight::where('cid', $this->cid)->whereNotNull('landed_at'))
            ->withCount('passengerLegs as pax')
            ->orderByDesc('landed_at')
            ->get(['id', 'callsign', 'dep', 'arr', 'aircraft_icao', 'departed_at', 'landed_at']);
    }

    /** Every passenger leg flown on this pilot's flights in the period, joined to its passenger. */
    private function legs(): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('passenger_flight_history')
            ->join('flights', 'flights.id', '=', 'passenger_flight_history.flight_id')
            ->join('passengers', 'passengers.id', '=', 'passenger_flight_history.passenger_id')
            ->where('flights.cid', $this->cid);

        if ($this->bounds() !== null) {
            [$from, $to] = $this->bounds();
            $query->where('flights.landed_at', '>=', $from)->where('flights.landed_at', '<', $to);
        }

        return $query;
    }

    private function inPeriod(Builder $query): Builder
    {
        if ($this->bounds() === null) {
            return $query;
        }

        [$from, $to] = $this->bounds();

        return $query->where('landed_at', '>=', $from)->where('landed_at', '<', $to);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable}|null from, and up to but not including; null for all time */
    private function bounds(): ?array
    {
        if ($this->lastDays !== null) {
            return [CarbonImmutable::now()->subDays($this->lastDays), CarbonImmutable::now()->addDay()];
        }

        if ($this->year === null) {
            return null;
        }

        $from = CarbonImmutable::create($this->year, 1, 1, 0, 0, 0, config('app.timezone'));

        return [$from, $from->addYear()];
    }

    private function summary(Collection $flights, Collection $airports): array
    {
        $pax = (int) $flights->sum('pax');
        $delivered = (int) $flights->sum('delivered');
        $withPax = $flights->where('pax', '>', 0);

        return [
            'flights' => $flights->count(),
            'flights_with_pax' => $withPax->count(),
            'pax' => $pax,
            'unique_pax' => (int) $this->legs()->distinct()->count('passenger_flight_history.passenger_id'),
            'delivered' => $delivered,
            'connecting' => $pax - $delivered,
            'minutes' => (int) $flights->sum('minutes'),
            'distance_nm' => (int) $flights->sum('distance_nm'),
            'pax_nm' => (int) $flights->sum(fn ($f) => $f->pax * ($f->distance_nm ?? 0)),
            'avg_pax' => $withPax->isEmpty() ? null : $pax / $withPax->count(),
            // Across flights that carried anyone: an empty ferry or a training flight says nothing about
            // how full the aircraft got.
            'avg_load' => $withPax->isEmpty() ? null : $withPax->avg('load'),
            'full_flights' => $flights->filter(fn ($f) => $f->pax > 0 && $f->pax >= $f->capacity)->count(),
            'airports' => $flights->pluck('dep')->merge($flights->pluck('arr'))->unique()->count(),
            'routes' => $flights->map(fn ($f) => $f->dep.'-'.$f->arr)->unique()->count(),
            'aircraft_types' => $flights->pluck('aircraft_icao')->filter()->unique()->count(),
            'first' => $flights->last()?->landed_at,
            'latest' => $flights->first()?->landed_at,
        ];
    }

    private function records(Collection $flights): array
    {
        $best = fn (string $key) => $flights->filter(fn ($f) => ($f->{$key} ?? 0) > 0)->sortByDesc($key)->first();

        return [
            'most_pax' => $best('pax'),
            'longest' => $best('distance_nm'),
            'longest_time' => $best('minutes'),
            'most_delivered' => $best('delivered'),
        ];
    }

    /** When OzPax first recorded a flight, by anyone: there's nothing to show before. */
    public static function flightsSince(): ?CarbonImmutable
    {
        $first = Flight::whereNotNull('landed_at')->min('landed_at');

        return $first !== null ? CarbonImmutable::parse($first)->startOfDay() : null;
    }

    /** @return array<int, array{label: string, long: string, end: CarbonImmutable, flights: int, pax: int, current: bool}> twelve months: the year chosen, or the last twelve */
    private function monthly(Collection $flights): array
    {
        $start = $this->year !== null
            ? CarbonImmutable::create($this->year, 1, 1, 0, 0, 0, config('app.timezone'))
            : CarbonImmutable::now()->startOfMonth()->subMonths(11);

        $byMonth = $flights->groupBy(fn ($f) => $f->landed_at->format('Y-m'));

        return collect(range(0, 11))->map(function (int $i) use ($start, $byMonth) {
            $month = $start->addMonths($i);
            $inMonth = $byMonth[$month->format('Y-m')] ?? collect();

            return [
                'label' => $month->format('M'),
                'long' => $month->format('F Y'),
                'end' => $month->addMonth(),
                'flights' => $inMonth->count(),
                'pax' => (int) $inMonth->sum('pax'),
                'current' => $month->isSameMonth(CarbonImmutable::now()),
            ];
        })->all();
    }

    private function routes(Collection $flights): Collection
    {
        return $flights->groupBy(fn ($f) => $f->dep.'-'.$f->arr)
            ->map(fn (Collection $group) => [
                'dep' => $group->first()->dep,
                'arr' => $group->first()->arr,
                'flights' => $group->count(),
                'pax' => (int) $group->sum('pax'),
                'distance_nm' => $group->first()->distance_nm,
            ])
            ->sortByDesc(fn ($r) => [$r['flights'], $r['pax']])->take(self::TOP)->values();
    }

    private function airports(Collection $flights, Collection $airports): Collection
    {
        $movements = [];
        foreach ($flights as $f) {
            foreach (['dep' => 'departures', 'arr' => 'arrivals'] as $end => $kind) {
                $movements[$f->{$end}] ??= ['icao' => $f->{$end}, 'name' => $airports[$f->{$end}]->name ?? null, 'departures' => 0, 'arrivals' => 0, 'pax' => 0];
                $movements[$f->{$end}][$kind]++;
                $movements[$f->{$end}]['pax'] += $f->pax;
            }
        }

        return collect($movements)->sortByDesc(fn ($a) => [$a['departures'] + $a['arrivals'], $a['pax']])->take(self::TOP)->values();
    }

    private function aircraft(Collection $flights): Collection
    {
        $names = AircraftType::whereIn('icao_type', $flights->pluck('aircraft_icao')->filter()->unique()->values())->pluck('name', 'icao_type');

        return $flights->filter(fn ($f) => filled($f->aircraft_icao))->groupBy('aircraft_icao')
            ->map(fn (Collection $group, string $type) => [
                'type' => $type,
                'name' => $names[$type] ?? null,
                'flights' => $group->count(),
                'pax' => (int) $group->sum('pax'),
                'minutes' => (int) $group->sum('minutes'),
            ])
            ->sortByDesc(fn ($a) => [$a['flights'], $a['pax']])->take(self::TOP)->values();
    }

    /** The passengers who have flown with this pilot more than once. */
    private function frequentFlyers(): Collection
    {
        return $this->legs()
            ->leftJoin('passenger_names', 'passenger_names.id', '=', 'passengers.name_id')
            ->groupBy('passengers.id', 'passenger_names.full_name', 'passengers.destination_icao', 'passengers.status')
            ->havingRaw('count(*) > 1')
            ->orderByDesc(DB::raw('count(*)'))
            ->orderByDesc(DB::raw('max(flights.landed_at)'))
            ->limit(5)
            ->get([
                'passengers.id',
                'passenger_names.full_name as name',
                'passengers.destination_icao as destination',
                'passengers.status',
                DB::raw('count(*) as legs'),
            ]);
    }

    /** Where this pilot sits among every pilot OzPAX tracked in the period, by passengers moved. */
    private function rank(): ?array
    {
        $query = DB::table('flights')
            ->leftJoin('passenger_flight_history', 'passenger_flight_history.flight_id', '=', 'flights.id')
            ->whereNotNull('flights.landed_at')
            ->groupBy('flights.cid');

        if ($this->bounds() !== null) {
            [$from, $to] = $this->bounds();
            $query->where('flights.landed_at', '>=', $from)->where('flights.landed_at', '<', $to);
        }

        $totals = $query->selectRaw('flights.cid as cid, count(passenger_flight_history.id) as pax')
            ->pluck('pax', 'cid')->map(fn ($n) => (int) $n);
        $mine = $totals[$this->cid] ?? null;

        if ($mine === null || $mine === 0) {
            return null;
        }

        return [
            'position' => $totals->filter(fn ($n) => $n > $mine)->count() + 1,
            'pilots' => $totals->count(),
            'share' => $mine / max(1, $totals->sum()),
        ];
    }

    /** Anything this pilot is flying right now, with who is on board. Not tied to the period. */
    private function live(): Collection
    {
        return FlightSession::where('cid', $this->cid)->where('relevant', true)
            ->withCount('boardedPassengers')
            ->orderByDesc('last_seen_at')
            ->get();
    }
}
