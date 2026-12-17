<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\InternationalDestination;
use App\Support\GreatCircle;

/**
 * Reroutes an overseas airport to the nearest international destination (a
 * field near Singapore becomes WSSS). VATPAC airports, Y codes and the
 * destinations themselves are never rerouted.
 */
class InternationalDestinationRouter
{
    /** @var array<string, true> */
    private array $vatpacIcaos;

    /** @var array<string, array{lat: float, lon: float}> */
    private array $destinations;

    public function __construct()
    {
        $this->vatpacIcaos = Airport::where('is_vatpac', true)->pluck('icao')->flip()->all();

        $destIcaos = InternationalDestination::pluck('icao');

        $this->destinations = Airport::whereIn('icao', $destIcaos)
            ->get(['icao', 'lat', 'lon'])
            ->keyBy('icao')
            ->map(fn (Airport $a) => ['lat' => (float) $a->lat, 'lon' => (float) $a->lon])
            ->all();
    }

    /** In VATPAC: flagged so from VATSpy or the FIR boundaries, or an Australian code (every Y... airport is). */
    public function isVatpac(?string $icao): bool
    {
        return $icao !== null && (isset($this->vatpacIcaos[$icao]) || str_starts_with($icao, 'Y'));
    }

    public function isDestination(?string $icao): bool
    {
        return $icao !== null && isset($this->destinations[$icao]);
    }

    /**
     * @param  array<string, array{lat: float, lon: float}>  $airportCoords  Coordinates for the airport being checked, keyed by icao.
     */
    public function reroute(?string $icao, array $airportCoords): ?string
    {
        if ($icao === null || $this->isVatpac($icao) || $this->isDestination($icao)) {
            return $icao;
        }

        $coords = $airportCoords[$icao] ?? null;

        // 0,0 means coordinates unknown (ZZZZ, typos): leave it as filed.
        if ($coords === null || $this->destinations === [] || ((float) $coords['lat'] === 0.0 && (float) $coords['lon'] === 0.0)) {
            return $icao;
        }

        $nearestIcao = null;
        $nearestDistance = null;

        foreach ($this->destinations as $destIcao => $destCoords) {
            $distance = GreatCircle::distanceNm($coords['lat'], $coords['lon'], $destCoords['lat'], $destCoords['lon']);

            if ($nearestDistance === null || $distance < $nearestDistance) {
                $nearestDistance = $distance;
                $nearestIcao = $destIcao;
            }
        }

        return $nearestIcao ?? $icao;
    }
}
