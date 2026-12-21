<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\Flight;
use App\Services\OzSystems\Members;
use App\Support\GreatCircle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The stats page: this week, last week and this month (UTC; weeks run Monday 0000Z to Sunday 2359Z), each with its
 * totals and its top pilots. Counted as the weekly roundup counts (PilotRoundup): a flight is one that landed in the
 * period, a passenger moved is one passenger on one of those flights, and a journey is completed when that flight
 * landed at the passenger's final destination.
 */
class NetworkStats
{
    /** Pilots on each leaderboard. */
    public const TOP = 3;

    /** Minutes a period still under way is kept before it's counted again; a finished one never changes. */
    private const CURRENT_CACHE_MINUTES = 5;

    private const FINISHED_CACHE_MINUTES = 24 * 60;

    public function __construct(private readonly Members $members) {}

    /**
     * @return array<string, array{label: string, from: CarbonImmutable, to: CarbonImmutable}> this week, last week, this month
     */
    public static function periods(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $week = $now->utc()->startOfWeek(CarbonImmutable::MONDAY);
        $month = $now->utc()->startOfMonth();

        return [
            'week' => ['label' => 'This week', 'from' => $week, 'to' => $week->addWeek()],
            'last-week' => ['label' => 'Last week', 'from' => $week->subWeek(), 'to' => $week],
            'month' => ['label' => $month->format('F'), 'from' => $month, 'to' => $month->addMonth()],
        ];
    }

    /**
     * @return array{totals: array<string, int>, leaders: array<string, array<int, array{cid: int, name: string, value: int}>>}
     */
    public function for(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $minutes = $to->isFuture() ? self::CURRENT_CACHE_MINUTES : self::FINISHED_CACHE_MINUTES;

        $stats = Cache::remember("network-stats:{$from->timestamp}:{$to->timestamp}", now()->addMinutes($minutes), fn () => $this->build($from, $to));

        // Names aren't cached: they come from OzSystems' copy, as each pilot chose to show them
        foreach ($stats['leaders'] as &$board) {
            foreach ($board as &$pilot) {
                $pilot['name'] = $this->members->find($pilot['cid'])?->fullName('FL') ?? 'CID '.$pilot['cid'];
            }
        }

        return $stats;
    }

    private function build(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $legs = DB::table('passenger_flight_history')
            ->join('passengers', 'passengers.id', '=', 'passenger_flight_history.passenger_id')
            ->whereNotNull('passenger_flight_history.flight_id')
            ->where('passenger_flight_history.landed_at', '>=', $from)
            ->where('passenger_flight_history.landed_at', '<', $to)
            ->groupBy('passenger_flight_history.flight_id')
            ->get([
                'passenger_flight_history.flight_id',
                DB::raw('count(*) as pax'),
                DB::raw('sum(case when passenger_flight_history.arr = passengers.destination_icao then 1 else 0 end) as delivered'),
            ])
            ->keyBy('flight_id');

        $flights = Flight::whereNotNull('landed_at')->where('landed_at', '>=', $from)->where('landed_at', '<', $to)
            ->get(['id', 'cid', 'dep', 'arr', 'departed_at', 'landed_at']);

        $airports = Airport::whereIn('icao', $flights->pluck('dep')->merge($flights->pluck('arr'))->unique()->map(fn ($icao) => (string) $icao)->values())
            ->get(['icao', 'lat', 'lon'])->keyBy('icao');

        $flights = $flights->map(function (Flight $f) use ($legs, $airports) {
            $a = $airports->get($f->dep);
            $b = $airports->get($f->arr);

            return [
                'cid' => (int) $f->cid,
                'pax' => (int) ($legs[$f->id]->pax ?? 0),
                'delivered' => (int) ($legs[$f->id]->delivered ?? 0),
                'minutes' => $f->departed_at && $f->landed_at->gt($f->departed_at) ? (int) $f->departed_at->diffInMinutes($f->landed_at) : 0,
                'distance_nm' => $a && $b ? (int) round(GreatCircle::distanceNm((float) $a->lat, (float) $a->lon, (float) $b->lat, (float) $b->lon)) : 0,
            ];
        });

        $pilots = $flights->groupBy('cid')->map(fn (Collection $own, $cid) => [
            'cid' => (int) $cid,
            'flights' => $own->count(),
            'passengers' => (int) $own->sum('pax'),
            'minutes' => (int) $own->sum('minutes'),
        ]);

        // Ties go to whoever did more of the other two, then the lower CID, so the order never flickers
        $top = fn (string $key, array $then) => $pilots
            ->filter(fn (array $p) => $p[$key] > 0)
            ->sortBy(fn (array $p) => [-$p[$key], ...array_map(fn ($k) => -$p[$k], $then), $p['cid']])
            ->take(self::TOP)
            ->map(fn (array $p) => ['cid' => $p['cid'], 'value' => $p[$key]])
            ->values()
            ->all();

        return [
            'totals' => [
                'flights' => $flights->count(),
                'pilots' => $pilots->count(),
                'passengers' => (int) $flights->sum('pax'),
                'delivered' => (int) $flights->sum('delivered'),
                'minutes' => (int) $flights->sum('minutes'),
                'distance_nm' => (int) $flights->sum('distance_nm'),
            ],
            'leaders' => [
                'flights' => $top('flights', ['minutes', 'passengers']),
                'passengers' => $top('passengers', ['flights', 'minutes']),
                'minutes' => $top('minutes', ['flights', 'passengers']),
            ],
        ];
    }
}
