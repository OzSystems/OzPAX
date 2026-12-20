<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Airport;
use App\Services\FirBoundaries;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Re-checks airports not from VATSpy against the VATPAC FIR boundaries and
 * fixes is_vatpac and fir_code.
 */
class ReclassifyVatpacAirports implements ShouldQueue
{
    use Queueable;

    public $timeout = 120;

    public $tries = 1;

    public function handle(FirBoundaries $firBoundaries): void
    {
        $airports = Airport::whereNull('fir_code')->get();
        $changed = 0;
        $list = [];

        foreach ($airports as $airport) {
            // lat=0 AND lon=0 together is the "unresolved coordinates" sentinel.
            if ((float) $airport->lat === 0.0 && (float) $airport->lon === 0.0) {
                continue;
            }

            $fir = $firBoundaries->findVatpacFir((float) $airport->lat, (float) $airport->lon);
            $shouldBeVatpac = $fir !== null;

            if ($airport->is_vatpac === $shouldBeVatpac && ! $shouldBeVatpac) {
                continue;
            }

            $airport->is_vatpac = $shouldBeVatpac;
            $airport->fir_code = $fir;
            $airport->save();
            $changed++;

            $list[] = ['icao' => $airport->icao, 'name' => $airport->name, 'vatpac' => $shouldBeVatpac, 'fir' => $fir];
        }

        ActivityLog::record('ReclassifyVatpacAirports', sprintf(
            'Checked %d Airlabs-resolved airports, reclassified %d.',
            $airports->count(),
            $changed
        ), array_filter(['reclassified' => array_slice($list, 0, 500)]));
    }
}
