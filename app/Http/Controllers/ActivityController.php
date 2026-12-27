<?php

namespace App\Http\Controllers;

use App\Jobs\RecordVatsimFlights;
use App\Models\ActivityLog;
use Cron\CronExpression;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Throwable;

/**
 * /console/activity: what the scheduled jobs, admin buttons and outside services reported (ActivityLog), and whether
 * each scheduled job is still running on time.
 */
class ActivityController extends Controller
{
    private const PER_PAGE = 50;

    /**
     * What each scheduled task does. When and how often comes from the schedule itself (schedule:list, as routes/console.php
     * sets it), so it can't drift from what really runs. Jobs listed in REPORTS write a line here when they finish.
     */
    public const LABELS = [
        'RecordVatsimFlights' => 'Reads the VATSIM feed',
        'GeneratePassengerItineraries' => 'Generates passengers',
        'GenerateEventPassengers' => 'VATSIM event passengers',
        'ExpireStrandedPassengers' => 'Strands passengers with no way on',
        'CalculateAirportTiers' => 'Recalculates airport tiers',
        'TopUpPassengerNamePool' => 'Tops up the name pool',
        'SyncAirports' => 'Downloads airports from VATSpy',
        'PurgeUnflownPassengers' => 'Deletes old passengers who never flew',
        'model:prune' => 'Prunes old decisions, history and activity lines',
        'ozsystems:sync' => 'Copies accounts from OzSystems',
    ];

    /** Tasks that report here, so can be late => minutes a run may take before it should have reported. */
    public const REPORTS = [
        'RecordVatsimFlights' => 2,
        'GeneratePassengerItineraries' => 15,
        'GenerateEventPassengers' => 10,
        'ExpireStrandedPassengers' => 15,
        'CalculateAirportTiers' => 15,
        'TopUpPassengerNamePool' => 15,
        'SyncAirports' => 30,
        'PurgeUnflownPassengers' => 30,
    ];

    /** Row colours on the log: category => [label, sources]. A source not listed here gets no colour. */
    public const CATEGORIES = [
        'generation' => ['Passenger generation', ['GeneratePassengerItineraries']],
        'events' => ['VATSIM events', ['GenerateEventPassengers']],
        'airports' => ['Airports and tiers', ['CalculateAirportTiers', 'SyncAirports', 'ReclassifyVatpacAirports']],
        'upkeep' => ['Passenger upkeep', ['ExpireStrandedPassengers', 'PurgeUnflownPassengers', 'RecalculateFlightReroutes', 'TopUpPassengerNamePool', 'PassengersReset']],
        'admin' => ['Admin buttons', ['Admin']],
        'services' => ['Outside services', ['AircraftEnginesDatabaseClient', 'FirBoundaries', 'RandomUserNameProvider']],
    ];

    /** Sources OzPAX no longer uses: their old lines stay off the page until they are pruned. */
    private const RETIRED = ['AirlabsClient'];

    public static function categoryOf(string $source): ?string
    {
        foreach (self::CATEGORIES as $key => [, $sources]) {
            if (in_array($source, $sources, true)) {
                return $key;
            }
        }

        return null;
    }

    /** Shortcuts above the list: name => [label, filter]. */
    public const VIEWS = [
        'all' => ['Everything', []],
        'generation' => ['Passenger generation', ['source' => 'GeneratePassengerItineraries']],
        'events' => ['VATSIM events', ['source' => 'GenerateEventPassengers']],
        'tiers' => ['Tier changes', ['source' => 'CalculateAirportTiers', 'changes' => true]],
        'problems' => ['Warnings and errors', ['problems' => true]],
        'admin' => ['Admin buttons', ['source' => 'Admin']],
    ];

    public function index(Request $request): View
    {
        $view = array_key_exists($request->query('view'), self::VIEWS) ? $request->query('view') : 'all';
        $filter = self::VIEWS[$view][1];
        $source = $request->query('source');

        if (is_string($source) && $source !== '' && $view === 'all') {
            $filter['source'] = $source;
        }

        $entries = ActivityLog::query()
            ->whereNotIn('source', self::RETIRED)
            ->when($filter['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($filter['problems'] ?? false, fn ($q) => $q->whereIn('level', ['warning', 'error']))
            // Runs that changed a tier: only those list the airports
            ->when($filter['changes'] ?? false, fn ($q) => $q->where('data', 'like', '%"tier_changes"%'))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('console.activity', [
            'entries' => $entries,
            'view' => $view,
            'source' => $filter['source'] ?? null,
            'sources' => ActivityLog::query()->whereNotIn('source', self::RETIRED)->distinct()->orderBy('source')->pluck('source'),
            'health' => $this->health(),
            'queue' => $this->queue(),
            'problems24h' => ActivityLog::whereNotIn('source', self::RETIRED)->whereIn('level', ['warning', 'error'])->where('created_at', '>=', now()->subDay())->count(),
        ]);
    }

    /**
     * Every scheduled task, as the scheduler has it, with its last report. Late: it hasn't reported since the last time
     * it was due (allowing REPORTS minutes for the run itself).
     *
     * @return array<string, array{label: string, every: string, expression: string, next: ?Carbon, reports: bool, last: ?Carbon, message: ?string, level: ?string, said: ?Carbon, failed: bool, late: bool}>
     */
    private function health(): array
    {
        $latest = ActivityLog::query()
            ->whereIn('source', array_keys(self::REPORTS))
            ->whereIn('id', ActivityLog::query()->selectRaw('max(id)')->groupBy('source'))
            ->get()
            ->keyBy('source');

        $now = now()->utc();
        $rows = [];

        foreach (self::scheduled() as $task) {
            $source = $task['source'];
            $entry = $latest[$source] ?? null;
            $last = $entry?->created_at;
            $repeat = $task['repeat_seconds'];

            if ($source === 'RecordVatsimFlights') {
                $beat = Cache::get(RecordVatsimFlights::LAST_RUN_KEY);
                $last = $beat ? Carbon::parse($beat) : null;
            }

            $cron = self::cron($task['expression']);
            $grace = self::REPORTS[$source] ?? 15;

            if ($cron === null) {
                $next = $due = null;
            } elseif ($repeat) {
                $next = $now->copy()->addSeconds($repeat - $now->second % $repeat);
                $due = $now->copy()->subMinutes($grace);
            } else {
                $next = Carbon::instance($cron->getNextRunDate($now, 0, false, 'UTC'));
                $due = Carbon::instance($cron->getPreviousRunDate($now->copy()->subMinutes($grace), 0, true, 'UTC'));
            }

            $reports = array_key_exists($source, self::REPORTS);

            $rows[$source.'|'.$task['expression']] = [
                'source' => $source,
                'label' => self::LABELS[$source] ?? $source,
                'every' => self::describe($task['expression'], $repeat),
                'expression' => $task['expression'],
                'next' => $next,
                'reports' => $reports,
                'last' => $last,
                'message' => $entry?->message,
                'level' => $entry?->level,
                'said' => $entry?->created_at,
                // An error from before the last good run is over: RecordVatsimFlights only reports here when it fails
                'failed' => $entry?->level === 'error' && ($last === null || $entry->created_at->gte($last)),
                'late' => $reports && ($last === null || ($due !== null && $last->lt($due))),
            ];
        }

        return $rows;
    }

    /**
     * The tasks routes/console.php schedules, read from `schedule:list --json`: source (a job's class name or a
     * command's name), cron expression and, for sub-minute tasks, how many seconds apart.
     *
     * @return array<int, array{source: string, expression: string, repeat_seconds: ?int}>
     */
    public static function scheduled(): array
    {
        return Cache::remember('console.activity.schedule', 300, function () {
            try {
                Artisan::call('schedule:list', ['--json' => true, '--timezone' => 'UTC']);
                $list = json_decode(trim(Artisan::output()), true);
            } catch (Throwable $e) {
                report($e);

                return [];
            }

            return collect(is_array($list) ? $list : [])->filter(fn ($t) => is_array($t) && isset($t['expression'], $t['command']))->map(fn (array $t) => [
                'source' => preg_match('/artisan[\'"]?\s+([\w:-]+)/', $t['command'], $m) ? $m[1] : class_basename(trim($t['command'])),
                'expression' => (string) $t['expression'],
                'repeat_seconds' => isset($t['repeat_seconds']) ? (int) $t['repeat_seconds'] : null,
            ])->values()->all();
        });
    }

    /** A cron expression in words where it's a common one: every 5 minutes, hourly at :21, daily at 03:30. */
    public static function describe(string $expression, ?int $repeatSeconds = null): string
    {
        if ($repeatSeconds) {
            return "every {$repeatSeconds} seconds";
        }

        $parts = preg_split('/\s+/', trim($expression));

        if (count($parts) !== 5 || $parts[2] !== '*' || $parts[3] !== '*' || $parts[4] !== '*') {
            return $expression;
        }

        [$minute, $hour] = $parts;

        return match (true) {
            $hour === '*' && $minute === '*' => 'every minute',
            $hour === '*' && (bool) preg_match('#^\*/(\d+)$#', $minute, $m) => "every {$m[1]} minutes",
            $hour === '*' && ctype_digit($minute) => sprintf('hourly at :%02d', $minute),
            ctype_digit($hour) && ctype_digit($minute) => sprintf('daily at %02d:%02d', $hour, $minute),
            default => $expression,
        };
    }

    private static function cron(string $expression): ?CronExpression
    {
        try {
            return new CronExpression($expression);
        } catch (Throwable) {
            return null;
        }
    }

    /** Jobs waiting for the queue worker, and jobs that failed in the last day - when the queue is the database. */
    private function queue(): ?array
    {
        try {
            if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
                return null;
            }

            return [
                'pending' => DB::table('jobs')->count(),
                'oldest' => ($at = DB::table('jobs')->min('created_at')) ? Carbon::createFromTimestamp($at) : null,
                'failed_24h' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count() : null,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
