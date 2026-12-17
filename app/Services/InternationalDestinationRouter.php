<?php

namespace App\Services;

use App\Models\Airport;
use App\Models\InternationalDestination;
use App\Support\GreatCircle;

/**
 * Reroutes a non-VATPAC dep/arr airport to the nearest curated
 * international_destinations entry (e.g. a small/alternate field near
 * Singapore gets rerouted to WSSS), so overseas flights collapse onto a
 * manageable set of recognised gateway airports for future passenger
 * routing. VATPAC airports are never rerouted - nor is any Australian (Y...)
 * code, even one our airport records don't place in VATPAC - and an airport
 * that's already itself a curated destination is left as-is. Only overseas
 * airports are ever rerouted.
 *
 * Shared by RecordVatsimFlights (rerouting newly-recorded flights) and
 * RecalculateFlightReroutes (re-applying the current destination list to
 * already-recorded flights, e.g. after adding new hubs).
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

        // lat=0 AND lon=0 is the "unresolved coordinates" sentinel written
        // by RecordVatsimFlights::resolveAirport when Airlabs has no data
        // (ZZZZ, typos, ...). Treating it as a real position snapped every
        // such airport to whichever hub is nearest the Gulf of Guinea
        // (FAOR), recording e.g. YSSY->ZZZZ as YSSY->FAOR.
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
