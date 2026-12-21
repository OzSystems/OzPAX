<?php

namespace App\Http\Controllers;

use App\Jobs\RecordVatsimFlights;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

    /** Each scheduled job (routes/console.php) => [what it does, how often, minutes before it counts as late]. */
    public const SCHEDULE = [
        'RecordVatsimFlights' => ['Reads the VATSIM feed', 'every 15 seconds', 2],
        'GeneratePassengerItineraries' => ['Generates passengers', 'hourly at :21', 125],
        'GenerateEventPassengers' => ['VATSIM event passengers', 'every 15 minutes', 35],
        'ExpireStrandedPassengers' => ['Strands passengers with no way on', 'hourly at :20', 125],
        'CalculateAirportTiers' => ['Recalculates airport tiers', 'hourly at :19', 125],
        'TopUpPassengerNamePool' => ['Tops up the name pool', 'hourly at :18', 125],
        'SyncAirports' => ['Downloads airports from VATSpy', 'daily', 60 * 26],
        'PurgeUnflownPassengers' => ['Deletes old passengers who never flew', 'daily at 03:20', 60 * 26],
    ];

    /** Row colours on the log: category => [label, sources]. A source not listed here gets no colour. */
    public const CATEGORIES = [
        'generation' => ['Passenger generation', ['GeneratePassengerItineraries']],
        'events' => ['VATSIM events', ['GenerateEventPassengers']],
        'airports' => ['Airports and tiers', ['CalculateAirportTiers', 'SyncAirports', 'ReclassifyVatpacAirports']],
        'upkeep' => ['Passenger upkeep', ['ExpireStrandedPassengers', 'PurgeUnflownPassengers', 'RecalculateFlightReroutes', 'TopUpPassengerNamePool', 'PassengersReset']],
        'admin' => ['Admin buttons', ['Admin']],
        'services' => ['Outside services', ['AircraftEnginesDatabaseClient', 'AirlabsClient', 'FirBoundaries', 'RandomUserNameProvider']],
    ];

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
            'sources' => ActivityLog::query()->distinct()->orderBy('source')->pluck('source'),
            'health' => $this->health(),
            'queue' => $this->queue(),
            'problems24h' => ActivityLog::whereIn('level', ['warning', 'error'])->where('created_at', '>=', now()->subDay())->count(),
        ]);
    }

    /** @return array<string, array{label: string, every: string, last: ?Carbon, message: ?string, level: ?string, late: bool}> */
    private function health(): array
    {
        $latest = ActivityLog::query()
            ->whereIn('source', array_keys(self::SCHEDULE))
            ->whereIn('id', ActivityLog::query()->selectRaw('max(id)')->groupBy('source'))
            ->get()
            ->keyBy('source');

        $rows = [];

        foreach (self::SCHEDULE as $source => [$label, $every, $lateAfter]) {
            $entry = $latest[$source] ?? null;
            $last = $entry?->created_at;

            if ($source === 'RecordVatsimFlights') {
                $beat = Cache::get(RecordVatsimFlights::LAST_RUN_KEY);
                $last = $beat ? Carbon::parse($beat) : null;
            }

            $rows[$source] = [
                'label' => $label,
                'every' => $every,
                'last' => $last,
                'message' => $entry?->message,
                'level' => $entry?->level,
                'late' => $last === null || $last->lt(now()->subMinutes($lateAfter)),
            ];
        }

        return $rows;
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
