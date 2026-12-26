<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\Flight;
use App\Models\FlightSession;
use App\Models\Passenger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The homepage's figures: what's live right now, then flights, passengers and pilots over all time and the last 24
 * hours, 7 days and 30 days, the last 14 days' flights day by day, and the week's busiest airports. Counts only - pilots are never named
 * (OzPAX keeps no names for them). Worked out at most every few minutes, so the homepage stays cheap.
 */
class HomeStats
{
    public const CACHE_KEY = 'home.stats.v2';

    private const CACHE_SECONDS = 300;

    private const CHART_DAYS = 14;

    /** The periods under each card's total: key => hours back. */
    public const PERIODS = ['day' => 24, 'week' => 24 * 7, 'month' => 24 * 30];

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
        $completed = Passenger::where('status', 'completed')->count();
        $stranded = Passenger::where('status', 'stranded')->count();

        // Each card's figure over all time and each period
        $figures = fn (callable $count) => ['total' => $count(null)]
            + array_map(fn (int $hours) => $count($now->copy()->subHours($hours)), self::PERIODS);

        return [
            'generated_at' => $now,
            'live' => [
                'flights' => FlightSession::onNetwork()->where('relevant', true)->count(),
                'airborne' => FlightSession::onNetwork()->where('relevant', true)->where('status', 'airborne')->count(),
                'waiting' => Passenger::where('status', 'waiting')->count(),
                'on_board' => Passenger::where('status', 'boarded')->count(),
                'pilots' => FlightSession::onNetwork()->where('relevant', true)->distinct()->count('cid'),
            ],
            'flights' => $figures(fn (?Carbon $since) => Flight::when($since, fn ($q) => $q->where('departed_at', '>=', $since))->count()),
            'passengers' => $figures(fn (?Carbon $since) => Passenger::when($since, fn ($q) => $q->where('generated_at', '>=', $since))->count()) + [
                'completed' => $completed,
                // Of the trips that are over: how many got there
                'success' => $completed + $stranded > 0 ? (int) round($completed / ($completed + $stranded) * 100) : null,
            ],
            'pilots' => $figures(fn (?Carbon $since) => Flight::when($since, fn ($q) => $q->where('departed_at', '>=', $since))->distinct()->count('cid')),
            'days' => $this->days($now),
            'airports' => $this->busiestAirports($week),
        ];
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
        $names = Airport::whereIn('icao', array_map('strval', array_keys($top)))->pluck('name', 'icao');

        return collect($top)->map(fn (int $n, string $icao) => ['icao' => $icao, 'name' => (string) ($names[$icao] ?? $icao), 'movements' => $n])->values()->all();
    }
}
