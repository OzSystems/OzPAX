<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\Flight;
use App\Support\GreatCircle;

/**
 * Why a recorded flight's dep or arr differs from what was filed, and what today's rules would make of it. Two
 * things change an airport:
 *
 * - an overseas airport is rerouted to the nearest international destination (InternationalDestinationRouter);
 * - a flight that lands somewhere other than its filed arrival - a diversion, or a mistyped arrival code - is
 *   recorded where it really landed, always a VATPAC airport (RecordVatsimFlights::findNearbyAirport).
 *
 * Anything else - a reroute today's list or VATPAC airports wouldn't give - is out of date, and recalculating
 * (RecalculateFlightReroutes) puts it right. Diversions are kept as they are: where a flight landed doesn't
 * change with the list.
 */
class FlightChangeAudit
{
    public const INTERNATIONAL = 'international';

    public const DIVERTED = 'diverted';

    public const UNKNOWN_CODE = 'unknown_code';

    public const OUTDATED = 'outdated';

    /** @var array<string, array{name: string, lat: float, lon: float}> */
    private array $airports;

    /** @var array<string, array{lat: float, lon: float}> */
    private array $coords;

    public function __construct(private InternationalDestinationRouter $router)
    {
        $this->airports = Airport::all(['icao', 'name', 'lat', 'lon'])
            ->keyBy('icao')
            ->map(fn (Airport $a) => ['name' => (string) $a->name, 'lat' => (float) $a->lat, 'lon' => (float) $a->lon])
            ->all();

        $this->coords = array_map(fn ($a) => ['lat' => $a['lat'], 'lon' => $a['lon']], $this->airports);
    }

    /**
     * Coordinates by icao, as the router takes them.
     *
     * @return array<string, array{lat: float, lon: float}>
     */
    public function coords(): array
    {
        return $this->coords;
    }

    /** Whether we know where an airport is: a code nobody recognised is stored at 0, 0. */
    public function isKnown(?string $icao): bool
    {
        $a = $icao === null ? null : ($this->airports[$icao] ?? null);

        return $a !== null && ! ($a['lat'] === 0.0 && $a['lon'] === 0.0);
    }

    /** A flight recorded where it landed rather than where it was filed to. */
    public function isDiversion(Flight $flight): bool
    {
        $filed = $flight->original_arr ?? $flight->arr;

        return $flight->arr !== null
            && $flight->arr !== $filed
            && $this->router->isVatpac($flight->arr)
            && $flight->arr !== $this->router->reroute($filed, $this->coords());
    }

    /**
     * What today's rules make of a flight: each end rerouted from what was filed, but a diversion kept.
     *
     * @return array{dep: ?string, arr: ?string}
     */
    public function expected(Flight $flight): array
    {
        $coords = $this->coords();

        return [
            'dep' => $this->router->reroute($flight->original_dep ?? $flight->dep, $coords),
            'arr' => $this->isDiversion($flight) ? $flight->arr : $this->router->reroute($flight->original_arr ?? $flight->arr, $coords),
        ];
    }

    /**
     * Each end of a flight that isn't what was filed: what it was filed as, what it is now, and why.
     *
     * @return list<array{end: string, from: string, to: string, kind: string, reason: string}>
     */
    public function changes(Flight $flight): array
    {
        $expected = $this->expected($flight);
        $changes = [];

        foreach (['dep', 'arr'] as $end) {
            $filed = $flight->{'original_'.$end};
            $now = $flight->{$end};

            if ($filed === null || $now === null || $filed === $now) {
                continue;
            }

            if ($now !== $expected[$end]) {
                $changes[] = [
                    'end' => $end, 'from' => $filed, 'to' => $now, 'kind' => self::OUTDATED,
                    'reason' => "Today’s rules give {$expected[$end]}: ".$this->why($end, $filed, $expected[$end])['reason'],
                ];

                continue;
            }

            $changes[] = ['end' => $end, 'from' => $filed, 'to' => $now] + $this->why($end, $filed, $now);
        }

        return $changes;
    }

    /**
     * Why an end filed as $filed is recorded as $now - for an end that changed, or one kept as filed.
     *
     * @return array{kind: ?string, reason: string}
     */
    public function why(string $end, ?string $filed, ?string $now): array
    {
        if ($filed === $now) {
            return ['kind' => null, 'reason' => match (true) {
                $this->router->isVatpac($filed) => "{$filed} is in VATPAC, so it’s kept as filed.",
                $this->router->isDestination($filed) => "{$filed} is an international destination itself.",
                ! $this->isKnown($filed) => "{$filed} isn’t an airport we know, so it’s kept as filed.",
                default => "{$filed} is kept as filed.",
            }];
        }

        if ($end === 'arr' && $this->router->isVatpac($now)) {
            if (! $this->isKnown($filed)) {
                return ['kind' => self::UNKNOWN_CODE, 'reason' => "{$filed} isn’t an airport we know (a mistyped code?), so the flight is recorded where it landed: {$now}."];
            }

            return ['kind' => self::DIVERTED, 'reason' => "Filed to {$filed}, but landed at {$now}, ".$this->nm($filed, $now).' nm away.'];
        }

        return ['kind' => self::INTERNATIONAL, 'reason' => "{$filed}".($this->isKnown($filed) && $this->airports[$filed]['name'] !== $filed ? ' ('.$this->airports[$filed]['name'].')' : '')
            ." is outside VATPAC, so it’s rerouted to the nearest international destination: {$now}, ".$this->nm($filed, $now).' nm away.'];
    }

    private function nm(string $from, string $to): string
    {
        if (! $this->isKnown($from) || ! $this->isKnown($to)) {
            return '?';
        }

        $a = $this->airports[$from];
        $b = $this->airports[$to];

        return number_format(GreatCircle::distanceNm($a['lat'], $a['lon'], $b['lat'], $b['lon']));
    }
}
