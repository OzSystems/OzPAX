<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\Flight;
use Illuminate\Support\Collection;

/**
 * A pilot's flights drawn over Australian airspace: every VATPAC airport they used, joined by the routes they flew.
 * Positions are in the units of public/images/australia-airspace.svg, which was drawn with this same projection.
 * public/js/route-map.js then spreads out crowded airports, labels them and lets the map zoom.
 */
class RouteMap
{
    // Equirectangular, true to scale at 27 S
    private const WEST = 94;

    private const NORTH = -7;

    private const PER_LON = 1000 / 77;

    private const PER_LAT = self::PER_LON / 0.891;

    // The part shown is only what was flown to: at least this wide, and never too tall or too flat
    private const MIN_WIDTH = 150;

    private const SHAPE = [1.7, 2.5];

    public function __construct(private InternationalDestinationRouter $router) {}

    /**
     * @param  Collection<int, Flight>  $flights
     * @return array{airports: array<int, array<string, mixed>>, routes: array<int, array<string, mixed>>, view: array{x: float, y: float, w: float, h: float}, overseas: bool}
     */
    public function build(Collection $flights): array
    {
        $records = Airport::whereIn('icao', $flights->pluck('dep')->merge($flights->pluck('arr'))->filter()->unique()->values())
            ->where(fn ($q) => $q->where('lat', '!=', 0)->orWhere('lon', '!=', 0))
            ->get(['icao', 'name', 'lat', 'lon'])->keyBy('icao');

        $airports = [];
        $routes = [];

        foreach ($flights as $flight) {
            if (! isset($records[$flight->dep], $records[$flight->arr])) {
                continue;
            }

            // A route wholly overseas has nothing to show here
            $here = array_filter([$flight->dep, $flight->arr], fn (string $icao) => $this->router->isVatpac($icao));

            if ($here === [] || $flight->dep === $flight->arr) {
                continue;
            }

            foreach ($here as $icao) {
                $airports[$icao] ??= ['icao' => $icao, 'name' => $records[$icao]->name, 'visits' => 0, 'routes' => []] + $this->point($records[$icao]);
                $airports[$icao]['visits']++;
            }

            // Both ways along a route are one line
            $ends = [$flight->dep, $flight->arr];
            sort($ends);
            $key = implode('-', $ends);
            $routes[$key] ??= ['ends' => $ends, 'from' => $this->point($records[$ends[0]]), 'to' => $this->point($records[$ends[1]]), 'flights' => 0, 'pax' => 0, 'overseas' => count($here) < 2];
            $routes[$key]['flights']++;
            $routes[$key]['pax'] += (int) $flight->pax;

            foreach ($here as $icao) {
                $airports[$icao]['routes'][$key] = true;
            }
        }

        $most = max([1, ...array_column($airports, 'visits')]);
        $airports = collect($airports)
            ->map(fn (array $a) => [...$a, 'routes' => count($a['routes']), 'r' => round(3.2 + 3.3 * sqrt($a['visits'] / $most), 1)])
            ->sortByDesc('visits')->values()->all();

        return [
            'airports' => $airports,
            // Most flown last, so drawn on top
            'routes' => collect($routes)->sortBy('flights')->values()->all(),
            'view' => $this->view($airports),
            'overseas' => collect($routes)->contains('overseas', true),
        ];
    }

    /** @return array{x: float, y: float} */
    private function point(Airport $airport): array
    {
        return [
            'x' => round(((float) $airport->lon - self::WEST) * self::PER_LON, 2),
            'y' => round((self::NORTH - (float) $airport->lat) * self::PER_LAT, 2),
        ];
    }

    /**
     * The part of the map to show: around the airports, with room for their labels.
     *
     * @param  array<int, array<string, mixed>>  $airports
     * @return array{x: float, y: float, w: float, h: float}
     */
    private function view(array $airports): array
    {
        [$xs, $ys] = [array_column($airports, 'x') ?: [0, 1000], array_column($airports, 'y') ?: [0, 560]];
        [$dx, $dy] = [max($xs) - min($xs), max($ys) - min($ys)];
        $w = max(self::MIN_WIDTH, $dx * 1.2);
        $h = $dy * 1.25;

        // The shape follows the airports, within reason; whichever side is short is widened
        $shape = max(self::SHAPE[0], min(self::SHAPE[1], $w / max($h, 1)));
        $w = max($w, $h * $shape);
        $h = $w / $shape;

        return [
            'x' => round((min($xs) + max($xs) - $w) / 2, 2),
            'y' => round((min($ys) + max($ys) - $h) / 2, 2),
            'w' => round($w, 2),
            'h' => round($h, 2),
        ];
    }
}
