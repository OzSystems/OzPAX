<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\Flight;
use Illuminate\Support\Collection;

/**
 * A pilot's flights drawn over Australian airspace: every VATPAC airport they used, joined by the routes they flew.
 * Positions are in the units of public/images/australia-airspace.svg, which was drawn with this same projection.
 */
class RouteMap
{
    // Equirectangular, true to scale at 27 S
    public const WIDTH = 1000;

    public const HEIGHT = 560;

    private const WEST = 94;

    private const NORTH = -7;

    private const PER_LON = 1000 / 77;

    private const PER_LAT = self::PER_LON / 0.891;

    // How far a route's curve bows out, as a share of its length
    private const BEND = 0.12;

    // Label size, and the left and right edges in view: a phone draws the map much smaller and crops its sides
    private const SCREENS = ['wide' => [13, 0, self::WIDTH], 'phone' => [26, 135, 865]];

    public function __construct(private InternationalDestinationRouter $router) {}

    /**
     * @param  Collection<int, Flight>  $flights
     * @return array{airports: array<int, array<string, mixed>>, routes: array<int, array<string, mixed>>, labels: array<string, array<int, array<string, mixed>>>, overseas: bool}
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
            $routes[$key] ??= ['ends' => $ends, 'path' => $this->curve($this->point($records[$ends[0]]), $this->point($records[$ends[1]])), 'flights' => 0, 'pax' => 0, 'overseas' => count($here) < 2];
            $routes[$key]['flights']++;
            $routes[$key]['pax'] += (int) $flight->pax;

            foreach ($here as $icao) {
                $airports[$icao]['routes'][$key] = true;
            }
        }

        $airports = collect($airports)
            ->map(fn (array $a) => [...$a, 'routes' => count($a['routes']), 'r' => round(min(9, 3.2 + sqrt($a['visits'])), 1)])
            ->sortByDesc('visits')->values()->all();

        return [
            'airports' => $airports,
            // Most flown last, so drawn on top
            'routes' => collect($routes)->sortBy('flights')->values()->all(),
            'labels' => array_map(fn (array $screen) => $this->labels($airports, ...$screen), self::SCREENS),
            'overseas' => collect($routes)->contains('overseas', true),
        ];
    }

    /** @return array{x: float, y: float} */
    private function point(Airport $airport): array
    {
        return [
            'x' => round(((float) $airport->lon - self::WEST) * self::PER_LON, 1),
            'y' => round((self::NORTH - (float) $airport->lat) * self::PER_LAT, 1),
        ];
    }

    private function curve(array $a, array $b): string
    {
        $x = round(($a['x'] + $b['x']) / 2 + ($b['y'] - $a['y']) * self::BEND, 1);
        $y = round(($a['y'] + $b['y']) / 2 - ($b['x'] - $a['x']) * self::BEND, 1);

        return "M{$a['x']} {$a['y']}Q{$x} {$y} {$b['x']} {$b['y']}";
    }

    /**
     * A code beside each airport, busiest first. One with no room on any side is left out; hovering its dot names it.
     *
     * @param  array<int, array<string, mixed>>  $airports  busiest first
     * @return array<int, array{icao: string, x: float, y: float, size: int}>
     */
    private function labels(array $airports, int $size, int $from, int $to): array
    {
        $width = $size * 2.9;
        $taken = array_map(fn (array $a) => [$a['x'] - $a['r'], $a['y'] - $a['r'], $a['x'] + $a['r'], $a['y'] + $a['r']], $airports);
        $labels = [];

        foreach ($airports as $a) {
            $gap = $a['r'] + 5;

            foreach ([[$gap, -$size / 2], [-$gap - $width, -$size / 2], [-$width / 2, -$gap - $size], [-$width / 2, $gap]] as [$dx, $dy]) {
                [$left, $top] = [$a['x'] + $dx, $a['y'] + $dy];
                $box = [$left, $top, $left + $width, $top + $size];

                if ($left < $from || $top < 0 || $box[2] > $to || $box[3] > self::HEIGHT
                    || collect($taken)->contains(fn (array $t) => $box[0] < $t[2] && $box[2] > $t[0] && $box[1] < $t[3] && $box[3] > $t[1])) {
                    continue;
                }

                $taken[] = $box;
                $labels[] = ['icao' => $a['icao'], 'x' => round($left, 1), 'y' => round($top + $size * 0.86, 1), 'size' => $size];
                break;
            }
        }

        return $labels;
    }
}
