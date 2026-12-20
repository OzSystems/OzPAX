<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Flight;
use App\Services\FlightChangeAudit;
use App\Services\InternationalDestinationRouter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Re-applies today's rules to every recorded flight - run it after adding or removing international
 * destinations, or after an airport's VATPAC flag is corrected. Each end is rerouted from what was filed
 * (original_dep/original_arr), never from an already rerouted value, and only an overseas airport is ever
 * rerouted (InternationalDestinationRouter). A diversion - a flight recorded where it really landed - is kept
 * (FlightChangeAudit::isDiversion). Old flights recorded before original_dep/original_arr existed get them
 * filled in.
 *
 * A preview ($apply false) changes nothing. Either way $report says what was (or would be) changed and why; an
 * applied run is kept as the last run for the console's changes page.
 */
class RecalculateFlightReroutes implements ShouldQueue
{
    use Queueable;

    public const LAST_RUN_KEY = 'reroutes.last_run';

    public const LAST_PREVIEW_KEY = 'reroutes.last_preview';

    // The report lists this many changed ends at most; the counts cover them all
    private const REPORT_ROWS = 500;

    public $timeout = 300;

    public $tries = 1;

    /** @var array<string, mixed> */
    public array $report = [];

    public function __construct(public bool $apply = true) {}

    public function handle(): void
    {
        $audit = new FlightChangeAudit(new InternationalDestinationRouter);

        $checked = 0;
        $flightsChanged = 0;
        $backfilled = 0;
        $byKind = [];
        $rows = [];

        Flight::query()->chunkById(500, function ($flights) use ($audit, &$checked, &$flightsChanged, &$backfilled, &$byKind, &$rows) {
            foreach ($flights as $flight) {
                $checked++;
                $flight->original_dep ??= $flight->dep;
                $flight->original_arr ??= $flight->arr;
                $needsBackfill = $flight->isDirty(['original_dep', 'original_arr']);

                $expected = $audit->expected($flight);
                $changed = false;

                foreach (['dep', 'arr'] as $end) {
                    if ($expected[$end] === $flight->{$end}) {
                        continue;
                    }

                    $why = $audit->why($end, $flight->{'original_'.$end}, $expected[$end]);
                    $kind = $why['kind'] ?? 'kept';
                    $byKind[$kind] = ($byKind[$kind] ?? 0) + 1;

                    if (count($rows) < self::REPORT_ROWS) {
                        $rows[] = [
                            'flight_id' => $flight->id,
                            'callsign' => $flight->callsign,
                            'date' => $flight->departed_at?->toDateString(),
                            'end' => $end,
                            'filed' => $flight->{'original_'.$end},
                            'was' => $flight->{$end},
                            'now' => $expected[$end],
                            'kind' => $kind,
                            'reason' => $why['reason'],
                        ];
                    }

                    $flight->{$end} = $expected[$end];
                    $changed = true;
                }

                $flightsChanged += $changed ? 1 : 0;
                $backfilled += $needsBackfill ? 1 : 0;

                if ($this->apply && ($changed || $needsBackfill)) {
                    $flight->save();
                }
            }
        });

        $this->report = [
            'applied' => $this->apply,
            'ran_at' => Carbon::now('UTC')->toIso8601String(),
            'checked' => $checked,
            'flights_changed' => $flightsChanged,
            'backfilled' => $backfilled,
            'by_kind' => $byKind,
            'rows' => $rows,
            'rows_capped' => array_sum($byKind) > count($rows),
        ];

        Cache::forever($this->apply ? self::LAST_RUN_KEY : self::LAST_PREVIEW_KEY, $this->report);

        ActivityLog::record('RecalculateFlightReroutes', sprintf(
            '%s %d of %d flight(s)%s.',
            $this->apply ? 'changed' : 'would change',
            $flightsChanged,
            $checked,
            $backfilled ? ", filled in what was filed for {$backfilled}" : ''
        ));
    }
}
