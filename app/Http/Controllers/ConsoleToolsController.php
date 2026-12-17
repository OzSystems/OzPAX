<?php

namespace App\Http\Controllers;

use App\Jobs\RecalculateFlightReroutes;
use App\Models\AircraftType;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\InternationalDestination;
use App\Services\FlightChangeAudit;
use App\Services\InternationalDestinationRouter;
use App\Services\VatSysPerformanceDataset;
use App\Support\InternationalAirports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * The console's developer pages: why recorded flights' airports changed (and recalculating them), and the aircraft
 * types flown. Developers only (see routes/web.php).
 */
class ConsoleToolsController extends Controller
{
    /**
     * Every recorded flight whose dep or arr isn't what was filed, grouped by change and kind, each with the
     * reason; the codes filed that aren't airports we know; and the last recalculation (and preview).
     */
    public function changes(): View
    {
        $audit = new FlightChangeAudit(new InternationalDestinationRouter);
        $groups = [];

        Flight::query()
            ->where(fn ($q) => $q->whereColumn('original_dep', '!=', 'dep')->orWhereColumn('original_arr', '!=', 'arr'))
            ->select(['id', 'callsign', 'dep', 'arr', 'original_dep', 'original_arr', 'departed_at'])
            ->chunkById(1000, function ($flights) use ($audit, &$groups) {
                foreach ($flights as $flight) {
                    foreach ($audit->changes($flight) as $change) {
                        $key = "{$change['kind']}|{$change['end']}|{$change['from']}|{$change['to']}";
                        $groups[$key] ??= $change + ['count' => 0, 'last' => null, 'callsigns' => []];
                        $groups[$key]['count']++;
                        $groups[$key]['last'] = max($groups[$key]['last'], $flight->departed_at?->toDateString());
                        if (count($groups[$key]['callsigns']) < 3 && ! in_array($flight->callsign, $groups[$key]['callsigns'], true)) {
                            $groups[$key]['callsigns'][] = $flight->callsign;
                        }
                    }
                }
            });

        $byKind = collect($groups)->sortByDesc('count')->groupBy('kind');

        return view('console.changes', [
            'kinds' => [
                FlightChangeAudit::OUTDATED => ['label' => 'Out of date', 'pill' => 'bad', 'about' => 'Changes today’s rules wouldn’t make, e.g. a VATPAC airport rerouted overseas, or a reroute to a destination that’s since been removed. Recalculating puts these right.'],
                FlightChangeAudit::INTERNATIONAL => ['label' => 'Rerouted overseas', 'pill' => 'good', 'about' => 'An airport outside VATPAC, moved to the nearest international destination.'],
                FlightChangeAudit::DIVERTED => ['label' => 'Diverted', 'pill' => 'warn', 'about' => 'The flight landed at a VATPAC airport other than the one filed, so it’s recorded where it really landed. Recalculating keeps these.'],
                FlightChangeAudit::UNKNOWN_CODE => ['label' => 'Mistyped arrival', 'pill' => 'quiet', 'about' => 'The arrival filed isn’t an airport we know, so the flight is recorded where it landed.'],
            ],
            'byKind' => $byKind,
            'unknownCodes' => $this->unknownCodes(),
            'lastRun' => Cache::get(RecalculateFlightReroutes::LAST_RUN_KEY),
            'lastPreview' => Cache::get(RecalculateFlightReroutes::LAST_PREVIEW_KEY),
        ]);
    }

    /** Previews (changes nothing) or applies today's rules to every recorded flight. */
    public function recalculateChanges(Request $request): RedirectResponse
    {
        set_time_limit(600);
        $apply = $request->input('mode') === 'apply';

        $job = new RecalculateFlightReroutes($apply);
        app()->call([$job, 'handle']);
        $report = $job->report;

        if ($apply) {
            Log::info("Console: flight reroutes recalculated by {$request->user()?->cid} - {$report['flights_changed']} changed.");
        }

        return redirect()->route('console.changes')->with('success', sprintf(
            '%s %s of %s flights%s - see the report below.',
            $apply ? 'Recalculated: changed' : 'Preview: recalculating would change',
            number_format($report['flights_changed']),
            number_format($report['checked']),
            $report['backfilled'] ? ' ('.number_format($report['backfilled']).' had what was filed filled in)' : ''
        ));
    }

    /**
     * Codes filed as a departure or arrival that aren't airports we know (stored at 0, 0 when nobody could
     * resolve them), with what those flights were recorded as.
     *
     * @return Collection<int, array{icao: string, as_dep: int, as_arr: int, recorded_as: array<string, int>}>
     */
    private function unknownCodes(): Collection
    {
        $unknown = Airport::where('lat', 0)->where('lon', 0)->pluck('icao');

        if ($unknown->isEmpty()) {
            return collect();
        }

        $codes = [];

        foreach (['dep', 'arr'] as $end) {
            Flight::whereIn('original_'.$end, $unknown)
                ->select('original_'.$end.' as code', $end.' as recorded', DB::raw('count(*) as n'))
                ->groupBy('original_'.$end, $end)
                ->get()
                ->each(function ($row) use (&$codes, $end) {
                    $codes[$row->code] ??= ['icao' => $row->code, 'as_dep' => 0, 'as_arr' => 0, 'recorded_as' => []];
                    $codes[$row->code]['as_'.$end] += (int) $row->n;
                    $as = ($row->recorded === $row->code ? 'kept' : $row->recorded);
                    $codes[$row->code]['recorded_as'][$as] = ($codes[$row->code]['recorded_as'][$as] ?? 0) + (int) $row->n;
                });
        }

        return collect($codes)->sortByDesc(fn ($c) => $c['as_dep'] + $c['as_arr'])->values();
    }

    /**
     * Every international destination - those on the standard list (InternationalAirports) by region, then any
     * other added by hand - with the recorded flights to and from each in the last 8 weeks and how many of those
     * were rerouted there; those on the list not added yet; and all of them on a map.
     */
    public function international(): View
    {
        $list = InternationalAirports::byIcao();
        $icaos = InternationalDestination::pluck('icao');
        $airports = Airport::whereIn('icao', $icaos->merge(array_keys($list)))->get(['icao', 'name', 'lat', 'lon', 'is_vatpac'])->keyBy('icao');
        $since = Carbon::now('UTC')->subWeeks(8);

        $flights = [];
        foreach (['dep', 'arr'] as $end) {
            Flight::whereIn($end, $icaos)->where('departed_at', '>=', $since)
                ->select($end.' as icao', DB::raw('count(*) as n'), DB::raw("sum(case when original_{$end} != {$end} then 1 else 0 end) as rerouted"))
                ->groupBy($end)->get()
                ->each(function ($row) use (&$flights) {
                    $flights[$row->icao]['flights'] = ($flights[$row->icao]['flights'] ?? 0) + (int) $row->n;
                    $flights[$row->icao]['rerouted'] = ($flights[$row->icao]['rerouted'] ?? 0) + (int) $row->rerouted;
                });
        }

        $row = fn (string $icao) => [
            'icao' => $icao,
            'name' => $airports[$icao]->name ?? $list[$icao]['name'] ?? $icao,
            'region' => $list[$icao]['region'] ?? 'other',
            'nonstop' => $list[$icao]['nonstop'] ?? null,
            'lat' => (float) ($airports[$icao]->lat ?? $list[$icao]['lat'] ?? 0),
            'lon' => (float) ($airports[$icao]->lon ?? $list[$icao]['lon'] ?? 0),
            'flights' => $flights[$icao]['flights'] ?? 0,
            'rerouted' => $flights[$icao]['rerouted'] ?? 0,
        ];

        $destinations = $icaos->map($row)->sortBy([['region', 'asc'], ['flights', 'desc']]);
        $missing = collect(array_keys($list))->diff($icaos)->map(fn ($icao) => $row($icao) + ['in_vatpac' => (bool) ($airports[$icao]->is_vatpac ?? false)])->values();

        return view('console.international', [
            'regions' => InternationalAirports::REGIONS + ['other' => 'Added by hand'],
            'byRegion' => $destinations->groupBy('region'),
            'total' => $destinations->count(),
            'missing' => $missing->where('in_vatpac', false)->values(),
            'inVatpac' => $missing->where('in_vatpac', true)->values(),
            'mapPoints' => $destinations->filter(fn ($d) => $d['lat'] !== 0.0 || $d['lon'] !== 0.0)->values(),
        ]);
    }

    /** Adds every airport on the standard list that isn't an international destination yet. */
    public function addInternational(Request $request): RedirectResponse
    {
        $result = InternationalAirports::addMissing();
        $added = count($result['added']);

        Log::info("Console: {$added} international destinations added by {$request->user()?->cid}".($added ? ': '.implode(', ', $result['added']) : ''));

        $message = $added === 0
            ? 'Every airport on the list is already an international destination.'
            : 'Added '.$added.' international destinations: '.implode(', ', $result['added']).'. Recalculate airport changes to reroute recorded flights to them.';

        if ($result['skipped_vatpac'] !== []) {
            $message .= ' Skipped as in VATPAC: '.implode(', ', $result['skipped_vatpac']).'.';
        }

        return redirect()->route('console.international')->with('success', $message);
    }

    /**
     * Every aircraft type seen in recorded flight history, most-flown first, plus the last vatSys Performance.xml
     * coverage check (see VatSysPerformanceDataset).
     */
    public function aircraftTypes(VatSysPerformanceDataset $dataset): View
    {
        $types = $this->aircraftTypeCounts();

        return view('console.aircraft-types', [
            'types' => $types,
            'totalFlights' => $types->sum('flights'),
            'maxFlights' => max(1, (int) $types->max('flights')),
            'lastCheck' => $dataset->lastCheck(),
        ]);
    }

    /**
     * Runs the Performance.xml coverage check on demand. A fetch or parse failure reports back on the page rather
     * than 500ing - this reaches out to GitHub, so being unreachable is a normal outcome, not a bug.
     */
    public function checkAircraftTypes(VatSysPerformanceDataset $dataset): RedirectResponse
    {
        $counts = $this->aircraftTypeCounts()->pluck('flights', 'icao')->all();

        try {
            $result = $dataset->check($counts);
        } catch (\Throwable $e) {
            return redirect()->route('console.aircraft-types')
                ->with('error', 'Could not check Performance.xml: '.$e->getMessage());
        }

        $missing = count($result['missing']);

        return redirect()->route('console.aircraft-types')->with('success', $missing === 0
            ? 'All '.$result['observed_types'].' recorded types are covered by Performance.xml.'
            : $missing.' of '.$result['observed_types'].' recorded types are missing from Performance.xml.');
    }

    /**
     * Flight history grouped by filed aircraft type, most-flown first, equal counts alphabetical. Names come from
     * our own aircraft_types rows where we have one.
     *
     * @return Collection<int, array{icao: string, name: ?string, flights: int}>
     */
    private function aircraftTypeCounts(): Collection
    {
        $names = AircraftType::pluck('name', 'icao_type');

        return Flight::select('aircraft_icao', DB::raw('count(*) as flights'))
            ->whereNotNull('aircraft_icao')
            ->where('aircraft_icao', '!=', '')
            ->groupBy('aircraft_icao')
            ->orderByDesc('flights')
            ->orderBy('aircraft_icao')
            ->get()
            ->map(fn ($row) => [
                'icao' => $row->aircraft_icao,
                'name' => $names[$row->aircraft_icao] ?? null,
                'flights' => (int) $row->flights,
            ]);
    }
}
