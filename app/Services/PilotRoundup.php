<?php

namespace App\Services;

use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\Passenger;
use App\Support\GreatCircle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The week's pilot roundup the OzSystems bot sends (its discord:pilot-roundup), read from /api/v1/roundup:
 * every flight OzPAX recorded landing in the period, the passengers on them, and a few highlights.
 *
 * As on /my-stats (PilotStats): a flight is a landed Flight row, a passenger moved is one
 * passenger_flight_history row, and a passenger is delivered when the leg landed at their final
 * destination. Pilots are given by CID only - OzSystems names them.
 */
class PilotRoundup
{
    private const SYDNEY = 'Australia/Sydney';

    /** The roundup's major airports, Nadi included. Every other Australian airport (an ICAO code starting Y) is regional; other airports overseas are neither. */
    public const MAJOR_AIRPORTS = ['YBCS', 'YBBN', 'YSSY', 'YMML', 'YPAD', 'YPPH', 'YPDN', 'NFFN'];

    public function __construct(private CarbonImmutable $from, private CarbonImmutable $to, private int $limit = 5) {}

    public function build(): array
    {
        $flights = Flight::whereNotNull('landed_at')
            ->where('landed_at', '>=', $this->from)->where('landed_at', '<', $this->to)
            ->withCount('passengerLegs as pax')
            ->get(['id', 'cid', 'callsign', 'dep', 'arr', 'aircraft_icao', 'departed_at', 'landed_at']);

        $airports = Airport::whereIn('icao', $flights->pluck('dep')->merge($flights->pluck('arr'))->unique()->values())
            ->get(['icao', 'name', 'lat', 'lon', 'is_vatpac'])->keyBy('icao');
        $types = AircraftType::whereIn('icao_type', $flights->pluck('aircraft_icao')->filter()->unique()->values())
            ->get(['icao_type', 'name', 'max_pax'])->keyBy('icao_type');

        $flights->each(function (Flight $f) use ($airports, $types) {
            $f->distance_nm = $this->distance($airports, $f->dep, $f->arr);
            $f->minutes = $f->departed_at && $f->landed_at->gt($f->departed_at) ? (int) $f->departed_at->diffInMinutes($f->landed_at) : 0;
            $f->capacity = (int) ($types[$f->aircraft_icao]->max_pax ?? AircraftType::FALLBACK_MAX_PAX);
            // Every recorded flight has at least one end in VATPAC (RecordVatsimFlights only records those)
            $depIn = (bool) ($airports[$f->dep]->is_vatpac ?? false);
            $arrIn = (bool) ($airports[$f->arr]->is_vatpac ?? false);
            $f->kind = $depIn && $arrIn ? 'domestic' : ($arrIn ? 'inbound' : 'outbound');
        });

        $pax = (int) $flights->sum('pax');
        $delivered = $this->legs()->whereColumn('passenger_flight_history.arr', 'passengers.destination_icao')->count();

        $movements = $this->airports($flights, $airports);

        return [
            'network' => 'VATPAC',
            'from' => $this->from->toIso8601ZuluString(),
            'to' => $this->to->toIso8601ZuluString(),
            'total' => [
                'flights' => $flights->count(),
                'pilots' => $flights->pluck('cid')->unique()->count(),
                'passengers' => $pax,
                'unique_passengers' => (int) $this->legs()->distinct()->count('passenger_flight_history.passenger_id'),
                'delivered' => $delivered,
                'connecting' => $pax - $delivered,
                'minutes' => (int) $flights->sum('minutes'),
                'distance_nm' => (int) $flights->sum('distance_nm'),
                'full_flights' => $flights->filter(fn ($f) => $f->pax > 0 && $f->pax >= $f->capacity)->count(),
                'generated' => Passenger::where('generated_at', '>=', $this->from)->where('generated_at', '<', $this->to)->count(),
                'airports' => $flights->pluck('dep')->merge($flights->pluck('arr'))->unique()->count(),
                'aircraft_types' => $flights->pluck('aircraft_icao')->filter()->unique()->count(),
                'average_minutes' => $flights->where('minutes', '>', 0)->isEmpty() ? 0 : (int) round($flights->where('minutes', '>', 0)->avg('minutes')),
            ],
            // Time in the air by kind of flight: domestic (both ends in VATPAC), inbound, or outbound
            'types' => collect(['domestic', 'inbound', 'outbound'])->mapWithKeys(fn (string $kind) => [$kind => [
                'flights' => $flights->where('kind', $kind)->count(),
                'minutes' => (int) $flights->where('kind', $kind)->sum('minutes'),
            ]])->all(),
            // Everything below is flights only: passenger figures stay in 'total' until the boarding work settles.
            // The pilots who flew the most, longest in the air first where that is even
            'most_flights' => $flights->groupBy('cid')
                ->map(fn (Collection $own, $cid) => [
                    'cid' => (int) $cid,
                    'flights' => $own->count(),
                    'minutes' => (int) $own->sum('minutes'),
                    'passengers' => (int) $own->sum('pax'),
                ])
                ->sortByDesc(fn ($p) => [$p['flights'], $p['minutes']])->take($this->limit)->values(),
            'longest_flights' => $flights->where('distance_nm', '>', 0)->sortByDesc('distance_nm')->take($this->limit)->values()
                ->map(fn (Flight $f) => $this->flight($f) + ['distance_nm' => $f->distance_nm, 'minutes' => $f->minutes]),
            'longest_time' => $flights->where('minutes', '>', 0)->sortBy(fn ($f) => [-$f->minutes, -($f->distance_nm ?? 0), $f->id])->take($this->limit)->values()
                ->map(fn (Flight $f) => $this->flight($f) + ['minutes' => $f->minutes, 'distance_nm' => $f->distance_nm]),
            'top_routes' => $flights->groupBy(fn ($f) => $f->dep.'-'.$f->arr)
                ->map(fn (Collection $g) => [
                    'dep' => $g->first()->dep, 'arr' => $g->first()->arr, 'flights' => $g->count(),
                    'pilots' => $g->pluck('cid')->unique()->count(), 'distance_nm' => $g->first()->distance_nm, 'passengers' => (int) $g->sum('pax'),
                ])
                ->sortBy(fn ($r) => [-$r['flights'], -$r['pilots'], $r['dep'].$r['arr']])->take($this->limit)->values(),
            'top_airports' => $movements->take($this->limit)->values(),
            'major_airports' => $movements->filter(fn ($a) => in_array($a['icao'], self::MAJOR_AIRPORTS, true))->take($this->limit)->values(),
            'regional_airports' => $movements->filter(fn ($a) => str_starts_with($a['icao'], 'Y') && ! in_array($a['icao'], self::MAJOR_AIRPORTS, true))->take($this->limit)->values(),
            // Both directions of a route together (YMML-YSSY and YSSY-YMML), airports in alphabetical order
            'top_route_pairs' => $flights->groupBy(fn ($f) => implode('-', collect([$f->dep, $f->arr])->sort()->all()))
                ->map(function (Collection $g, string $key) {
                    [$a, $b] = explode('-', $key, 2);

                    return [
                        'a' => $a, 'b' => $b, 'flights' => $g->count(),
                        'a_to_b' => $g->where('dep', $a)->count(), 'b_to_a' => $g->where('dep', $b)->count(),
                        'pilots' => $g->pluck('cid')->unique()->count(), 'distance_nm' => $g->first()->distance_nm,
                    ];
                })
                ->sortBy(fn ($r) => [-$r['flights'], -$r['pilots'], $r['a'].$r['b']])->take($this->limit)->values(),
            'top_aircraft' => $flights->filter(fn ($f) => filled($f->aircraft_icao))->groupBy('aircraft_icao')
                ->map(fn (Collection $g, string $type) => [
                    'type' => $type, 'name' => $types[$type]->name ?? null, 'flights' => $g->count(),
                    'pilots' => $g->pluck('cid')->unique()->count(), 'minutes' => (int) $g->sum('minutes'), 'passengers' => (int) $g->sum('pax'),
                ])
                ->sortBy(fn ($a) => [-$a['flights'], -$a['minutes'], $a['type']])->take($this->limit)->values(),
            // Airlines by the ICAO designator a callsign starts with (QFA401, VOZ821); private and other callsigns are left out
            'top_airlines' => $flights->map(fn ($f) => preg_match('/^([A-Z]{3})\d/', strtoupper((string) $f->callsign), $m) ? [$m[1], $f->cid] : null)
                ->filter()->groupBy(0)
                ->map(fn (Collection $g, string $code) => ['code' => $code, 'flights' => $g->count(), 'pilots' => $g->pluck(1)->unique()->count()])
                ->sortBy(fn ($a) => [-$a['flights'], -$a['pilots'], $a['code']])->take($this->limit)->values(),
            // The pilot who landed at, or left, the most different airports
            'most_airports' => $flights->groupBy('cid')
                ->map(fn (Collection $own, $cid) => ['cid' => (int) $cid, 'airports' => $own->pluck('dep')->merge($own->pluck('arr'))->unique()->count(), 'flights' => $own->count()])
                ->sortBy(fn ($p) => [-$p['airports'], -$p['flights'], $p['cid']])->first(),
            'busiest_day' => $flights->groupBy(fn ($f) => $f->landed_at->setTimezone(self::SYDNEY)->format('Y-m-d'))
                ->map(fn (Collection $g, string $date) => ['date' => $date, 'flights' => $g->count(), 'pilots' => $g->pluck('cid')->unique()->count(), 'passengers' => (int) $g->sum('pax')])
                ->sortBy(fn ($d) => [-$d['flights'], -$d['pilots'], $d['date']])->first(),
            'frequent_flyer' => $this->frequentFlyer($airports),
            'epic_journey' => $this->epicJourney($airports),
        ];
    }

    private function flight(Flight $f): array
    {
        return [
            'cid' => (int) $f->cid,
            'callsign' => $f->callsign,
            'dep' => $f->dep,
            'arr' => $f->arr,
            'aircraft' => $f->aircraft_icao,
            'landed_at' => $f->landed_at->toIso8601ZuluString(),
        ];
    }

    /** Every passenger leg landed in the period, joined to its passenger. */
    private function legs(): Builder
    {
        return DB::table('passenger_flight_history')
            ->join('passengers', 'passengers.id', '=', 'passenger_flight_history.passenger_id')
            ->where('passenger_flight_history.landed_at', '>=', $this->from)
            ->where('passenger_flight_history.landed_at', '<', $this->to);
    }

    private function airports(Collection $flights, Collection $airports): Collection
    {
        $movements = [];
        foreach ($flights as $f) {
            foreach ([$f->dep, $f->arr] as $icao) {
                $movements[$icao] ??= ['icao' => $icao, 'name' => $airports[$icao]->name ?? null, 'movements' => 0, 'departures' => 0, 'arrivals' => 0, 'passengers' => 0];
                $movements[$icao]['movements']++;
                $movements[$icao]['passengers'] += $f->pax;
            }
            $movements[$f->dep]['departures']++;
            $movements[$f->arr]['arrivals']++;
        }

        return collect($movements)->sortBy(fn ($a) => [-$a['movements'], $a['icao']])->values();
    }

    /** The passenger who flew the most legs in the period, and where those legs took them. */
    private function frequentFlyer(Collection $airports): ?array
    {
        $top = $this->legs()
            ->groupBy('passenger_flight_history.passenger_id')
            ->orderByDesc(DB::raw('count(*)'))
            ->orderBy('passenger_flight_history.passenger_id')
            ->selectRaw('passenger_flight_history.passenger_id as id, count(*) as legs')
            ->first();

        if ($top === null || $top->legs < 2) {
            return null;
        }

        $legs = $this->legs()->where('passenger_flight_history.passenger_id', $top->id)
            ->orderBy('passenger_flight_history.landed_at')
            ->get(['passenger_flight_history.dep', 'passenger_flight_history.arr']);

        return [
            'name' => $this->passengerName($top->id),
            'legs' => (int) $top->legs,
            'route' => $legs->pluck('dep')->push($legs->last()->arr)->values()->all(),
            'distance_nm' => (int) $legs->sum(fn ($l) => $this->distance($airports, $l->dep, $l->arr) ?? 0),
        ];
    }

    /**
     * Of the passengers who reached their final destination in the period, the one whose whole journey took
     * the most flights (the longest, where that is even): where they set out from, and how long it took.
     */
    private function epicJourney(Collection $airports): ?array
    {
        $finished = $this->legs()->whereColumn('passenger_flight_history.arr', 'passengers.destination_icao')
            ->pluck('passenger_flight_history.passenger_id')->unique()->values();

        if ($finished->isEmpty()) {
            return null;
        }

        $best = null;
        foreach ($finished->chunk(500) as $ids) {
            $journeys = DB::table('passenger_flight_history')->whereIn('passenger_id', $ids->all())
                ->orderBy('landed_at')->get(['passenger_id', 'dep', 'arr', 'departed_at', 'landed_at'])->groupBy('passenger_id');

            foreach ($journeys as $id => $legs) {
                $journey = [
                    'id' => (int) $id,
                    'legs' => $legs->count(),
                    'route' => $legs->pluck('dep')->push($legs->last()->arr)->values()->all(),
                    'distance_nm' => (int) $legs->sum(fn ($l) => $this->distance($airports, $l->dep, $l->arr) ?? 0),
                    'started_at' => $legs->first()->departed_at ?? $legs->first()->landed_at,
                    'finished_at' => $legs->last()->landed_at,
                ];
                if ($best === null || [$journey['legs'], $journey['distance_nm']] > [$best['legs'], $best['distance_nm']]) {
                    $best = $journey;
                }
            }
        }

        if ($best === null || $best['legs'] < 2) {
            return null;
        }

        $hours = (int) round(CarbonImmutable::parse($best['started_at'])->diffInMinutes(CarbonImmutable::parse($best['finished_at'])) / 60);

        return [
            'name' => $this->passengerName($best['id']),
            'legs' => $best['legs'],
            'route' => $best['route'],
            'distance_nm' => $best['distance_nm'],
            'hours' => $hours,
        ];
    }

    private function passengerName(int $id): ?string
    {
        return DB::table('passengers')->leftJoin('passenger_names', 'passenger_names.id', '=', 'passengers.name_id')
            ->where('passengers.id', $id)->value('passenger_names.full_name');
    }

    /** Great-circle distance, for airports we have; null when one is missing. */
    private function distance(Collection $airports, ?string $dep, ?string $arr): ?int
    {
        $a = $airports[$dep] ?? null;
        $b = $airports[$arr] ?? null;

        if (! $a || ! $b) {
            // Airports only on a passenger's earlier legs: looked up once, then kept
            foreach (array_filter([$a ? null : $dep, $b ? null : $arr]) as $icao) {
                $airports[$icao] = Airport::where('icao', $icao)->first(['icao', 'name', 'lat', 'lon']);
            }
            $a = $airports[$dep] ?? null;
            $b = $airports[$arr] ?? null;
        }

        return $a && $b ? (int) round(GreatCircle::distanceNm((float) $a->lat, (float) $a->lon, (float) $b->lat, (float) $b->lon)) : null;
    }
}
