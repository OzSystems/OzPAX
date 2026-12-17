<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The homepage's figures: what's live right now, then flights, passengers and pilots over all time and the last 7
 * days, the last 14 days' flights day by day, and the week's busiest airports. Counts only - pilots are never named
 * (OzPAX keeps no names for them). Worked out at most every few minutes, so the homepage stays cheap.
 */
class HomeStats
{
    private const CACHE_KEY = 'home.stats';

    private const CACHE_SECONDS = 300;

    private const CHART_DAYS = 14;

    /** @return array<string, mixed> */
    public function get(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->build());
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $now = Carbon::now('UTC');
        $week = $now->copy()->subDays(7);
        $flights = Flight::query();
        $flightsThisWeek = Flight::where('departed_at', '>=', $week);

        $legs = PassengerFlightHistory::count();
        $legsThisWeek = PassengerFlightHistory::where('landed_at', '>=', $week)->count();
        $completed = Passenger::where('status', 'completed')->count();
        $stranded = Passenger::where('status', 'stranded')->count();
        $weekFlightCount = (clone $flightsThisWeek)->count();

        return [
            'generated_at' => $now,
            'live' => [
                'flights' => FlightSession::where('relevant', true)->count(),
                'airborne' => FlightSession::where('relevant', true)->where('status', 'airborne')->count(),
                'waiting' => Passenger::where('status', 'waiting')->count(),
                'on_board' => Passenger::where('status', 'boarded')->count(),
                'pilots' => FlightSession::where('relevant', true)->distinct()->count('cid'),
            ],
            'flights' => [
                'total' => (clone $flights)->count(),
                'week' => $weekFlightCount,
                'route' => $this->busiestRoute($week),
                'aircraft' => (clone $flightsThisWeek)->whereNotNull('aircraft_icao')->where('aircraft_icao', '!=', '')
                    ->selectRaw('aircraft_icao, count(*) as n')->groupBy('aircraft_icao')->orderByDesc('n')->first()?->aircraft_icao,
            ],
            'passengers' => [
                'total' => Passenger::count(),
                'completed' => $completed,
                // Of the trips that are over: how many got there
                'success' => $completed + $stranded > 0 ? (int) round($completed / ($completed + $stranded) * 100) : null,
                'legs' => $legs,
                'legs_week' => $legsThisWeek,
            ],
            'pilots' => [
                'total' => (clone $flights)->distinct()->count('cid'),
                'week' => (clone $flightsThisWeek)->distinct()->count('cid'),
                // Passengers on board an average flight this week
                'per_flight' => $weekFlightCount > 0 ? round($legsThisWeek / $weekFlightCount, 1) : null,
            ],
            'days' => $this->days($now),
            'airports' => $this->busiestAirports($week),
        ];
    }

    /** @return array{dep: string, arr: string, flights: int}|null */
    private function busiestRoute(Carbon $since): ?array
    {
        $row = Flight::where('departed_at', '>=', $since)
            ->selectRaw('dep, arr, count(*) as n')->groupBy('dep', 'arr')->orderByDesc('n')->first();

        return $row ? ['dep' => $row->dep, 'arr' => $row->arr, 'flights' => (int) $row->n] : null;
    }

    /**
     * Flights recorded each day (UTC) for the last CHART_DAYS days, oldest first, today last (so far).
     *
     * @return list<array{date: Carbon, flights: int}>
     */
    private function days(Carbon $now): array
    {
        $start = $now->copy()->startOfDay()->subDays(self::CHART_DAYS - 1);
        $counts = Flight::where('departed_at', '>=', $start)->pluck('departed_at')
            ->countBy(fn ($at) => Carbon::parse($at)->utc()->toDateString());

        return collect(range(0, self::CHART_DAYS - 1))->map(function (int $i) use ($start, $counts) {
            $date = $start->copy()->addDays($i);

            return ['date' => $date, 'flights' => (int) ($counts[$date->toDateString()] ?? 0)];
        })->all();
    }

    /**
     * The week's five busiest airports by movements (departures plus arrivals).
     *
     * @return list<array{icao: string, name: string, movements: int}>
     */
    private function busiestAirports(Carbon $since): array
    {
        $movements = [];

        foreach (['dep', 'arr'] as $end) {
            Flight::where('departed_at', '>=', $since)->whereNotNull($end)
                ->selectRaw("{$end} as icao, count(*) as n")->groupBy($end)->get()
                ->each(function ($row) use (&$movements) {
                    $movements[$row->icao] = ($movements[$row->icao] ?? 0) + (int) $row->n;
                });
        }

        arsort($movements);
        $top = array_slice($movements, 0, 5, true);
        $names = Airport::whereIn('icao', array_keys($top))->pluck('name', 'icao');

        return collect($top)->map(fn (int $n, string $icao) => ['icao' => $icao, 'name' => (string) ($names[$icao] ?? $icao), 'movements' => $n])->values()->all();
    }
}
