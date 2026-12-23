<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CountPageVisit;
use App\Models\Airport;
use App\Models\BoardingDecision;
use App\Models\InternationalDestination;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Services\ItineraryViability;
use App\Services\PassengerOptions;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The passenger decision console: why passengers did or didn't board each flight (BoardingDecision), and what
 * happened to them along the way (PassengerEvent, passenger_flight_history), and the reports. Each page behind its
 * OzPAX attribute (App\Support\Access, see routes/web.php).
 */
class ConsoleController extends Controller
{
    /**
     * A boarding lock by where its flight goes: domestic and outbound leave a VATPAC airport, the rest an
     * international one (only recorded before those stopped being decided - see PassengerBoardingEngine).
     */
    public const LOCK_KINDS = [
        'domestic' => 'Domestic',
        'outbound' => 'Outbound',
        'international' => 'From an international airport',
    ];

    public static function lockKind(bool $fromInternational, bool $toInternational): string
    {
        return match (true) {
            $fromInternational && $toInternational => 'overseas',
            $fromInternational => 'inbound',
            $toInternational => 'outbound',
            default => 'domestic',
        };
    }

    private function whereLockKind($query, string $kind)
    {
        $international = InternationalDestination::select('icao');

        return match ($kind) {
            'domestic' => $query->whereNotIn('dep', $international)->where(fn ($q) => $q->whereNull('arr')->orWhereNotIn('arr', InternationalDestination::select('icao'))),
            'outbound' => $query->whereNotIn('dep', $international)->whereIn('arr', InternationalDestination::select('icao')),
            'international' => $query->whereIn('dep', $international),
        };
    }

    /** Boarding decisions listed per waiting spell before the rest are left off. */
    private const DECISIONS_PER_SPELL = 400;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $airport = strtoupper(trim((string) $request->query('airport', '')));
        $callsign = strtoupper(trim((string) $request->query('callsign', '')));
        $kind = array_key_exists($request->query('kind'), self::LOCK_KINDS) ? (string) $request->query('kind') : '';

        $passengers = new Collection;

        // The console home for someone who holds only reports or admin: their buttons, no boarding locks
        if (! $request->user()->can(Access::VIEW_DECISIONS)) {
            return view('console.index', ['search' => '', 'airport' => '', 'callsign' => '', 'kind' => '', 'kinds' => collect(), 'passengers' => $passengers, 'decisions' => collect()]);
        }

        if ($search !== '') {
            $passengers = Passenger::with('name')
                ->when(
                    ctype_digit($search),
                    fn ($q) => $q->where('id', (int) $search),
                    fn ($q) => $q->whereHas('name', fn ($n) => $n->where('full_name', 'like', '%'.addcslashes($search, '%_\\').'%'))
                )
                ->latest('id')
                ->limit(50)
                ->get();
        }

        $decisions = BoardingDecision::query()
            ->when($airport !== '', fn ($q) => $q->where(fn ($w) => $w->where('dep', $airport)->orWhere('arr', $airport)))
            ->when($callsign !== '', fn ($q) => $q->where('callsign', $callsign))
            ->when($kind !== '', fn ($q) => $this->whereLockKind($q, $kind))
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'callsign', 'cid', 'dep', 'arr', 'aircraft_icao', 'seats', 'waiting', 'wanted_terminus', 'wanted_connection', 'boarded', 'decided_at']);

        // Which end of each flight is international, for its badge
        $international = InternationalDestination::whereIn('icao', $decisions->pluck('dep')->merge($decisions->pluck('arr'))->filter()->unique())
            ->pluck('icao')->flip();
        $kinds = $decisions->mapWithKeys(fn (BoardingDecision $d) => [$d->id => self::lockKind(isset($international[$d->dep]), $d->arr !== null && isset($international[$d->arr]))]);

        return view('console.index', compact('search', 'airport', 'callsign', 'kind', 'kinds', 'passengers', 'decisions'));
    }

    /**
     * Every itinerary under way checked against today's rules: how many can still get where they're going, and why
     * the rest can't (ItineraryViability).
     */
    public function viability(ItineraryViability $viability): View
    {
        set_time_limit(120);
        // Every trip under way, against the whole traffic graph and its route matrices
        if (ini_get('memory_limit') !== '-1' && ini_parse_quantity(ini_get('memory_limit')) < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }

        return view('console.viability', ['report' => $viability->report()]);
    }

    /**
     * A random waiting passenger on a route from the viability report's countdown, with that long left, shown with
     * their options on the live map.
     */
    public function viabilityPassenger(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'from' => 'required|string|size:4',
            'to' => 'required|string|size:4',
            'days' => 'required|integer|min:0|max:'.(count(ItineraryViability::countdownDays()) - 2),
        ]);
        [$after, $until] = ItineraryViability::countdownRange((int) $data['days'], Carbon::now());

        $id = Passenger::where('status', 'waiting')
            ->whereNull('vatsim_event_id')
            ->where('current_icao', strtoupper($data['from']))
            ->where('destination_icao', strtoupper($data['to']))
            ->when($after, fn ($q) => $q->where('expires_at', '>', $after))
            ->when($until, fn ($q) => $q->where('expires_at', '<=', $until))
            ->inRandomOrder()
            ->value('id');

        abort_if($id === null, 404, 'Nobody on that route has that long left any more.');

        return redirect()->to(route('live')."#passenger={$id}&options");
    }

    /**
     * How often the public pages are opened (page_visits, see CountPageVisit): each browser counted at most once
     * per page per hour.
     */
    public function visits(): View
    {
        $now = now();
        $windows = [
            'hour' => $now->copy()->startOfHour(),
            'day' => $now->copy()->subDay(),
            'week' => $now->copy()->subWeek(),
            'month' => $now->copy()->subDays(30),
        ];

        $totals = [];

        foreach (CountPageVisit::PAGES as $page => $label) {
            $row = ['label' => $label];

            foreach ($windows as $key => $since) {
                $row[$key] = (int) DB::table('page_visits')->where('page', $page)->where('hour', '>=', $since)->sum('visits');
            }

            $row['all'] = (int) DB::table('page_visits')->where('page', $page)->sum('visits');
            $totals[$page] = $row;
        }

        // The last 48 hours, hour by hour, oldest first
        $since = $now->copy()->startOfHour()->subHours(47);
        $byHour = DB::table('page_visits')->where('hour', '>=', $since)->get(['page', 'hour', 'visits'])
            ->groupBy('page')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($r) => [Carbon::parse($r->hour)->format('Y-m-d H') => (int) $r->visits]));

        $hours = collect(range(0, 47))->map(fn (int $i) => $since->copy()->addHours($i));
        $peak = max(1, (int) $byHour->flatten()->max());

        return view('console.visits', compact('totals', 'byHour', 'hours', 'peak'));
    }

    public function decision(Request $request, BoardingDecision $decision): View
    {
        $thisFlight = $decision->flight_session_id;

        // Shown in full: only passengers this flight mattered to - they wanted it, or weighed it as a connection
        // and turned it down. Everyone else (waiting for something else entirely, or who chose another flight on
        // the ground) is only summarised.
        [$groups, $unaffected] = collect($decision->groups)
            ->sortByDesc('count')
            ->values()
            ->partition(fn (array $group) => $group['outcome'] === 'this'
                || collect($group['scores'] ?? [])->contains('session_id', $thisFlight));
        $callsigns = collect($decision->candidates)->pluck('callsign', 'session_id');

        $boarded = Passenger::with('name')
            ->whereIn('id', PassengerEvent::where('boarding_decision_id', $decision->id)->where('type', PassengerEvent::BOARDED)->limit(1000)->pluck('passenger_id'))
            ->get(['id', 'name_id', 'destination_icao', 'status']);

        $unaffectedByReason = $unaffected->groupBy(fn (array $group) => $group['outcome'] === 'other' ? 'chose_other' : $group['reason'])
            ->map(fn (Collection $groups) => ['passengers' => $groups->sum('count'), 'groups' => $groups->values()])
            ->sortByDesc('passengers');

        // Opened from a passenger's timeline: their own decision at this lock, at the top
        $passenger = null;
        $passengerGroup = null;

        if (ctype_digit((string) $request->query('passenger'))) {
            $passenger = Passenger::with('name')->find((int) $request->query('passenger'));

            if ($passenger !== null) {
                $legs = PassengerFlightHistory::where('passenger_id', $passenger->id)->where('landed_at', '<=', $decision->decided_at)->count();
                $passengerGroup = $decision->groupFor($passenger->destination_icao, $legs);
            }
        }

        return view('console.decision', compact('decision', 'groups', 'unaffected', 'unaffectedByReason', 'callsigns', 'boarded', 'passenger', 'passengerGroup'));
    }

    public function passenger(Passenger $passenger, PassengerOptions $passengerOptions): View
    {
        $passenger->load('name');
        $history = PassengerFlightHistory::where('passenger_id', $passenger->id)->orderBy('landed_at')->get();
        $events = PassengerEvent::where('passenger_id', $passenger->id)->orderBy('created_at')->orderBy('id')->get();
        $origin = $history->first()->dep ?? $passenger->origin_icao;

        $timeline = collect([[
            'at' => $passenger->generated_at,
            'kind' => 'generated',
            'text' => "Generated at {$origin}, bound for {$passenger->destination_icao}.",
        ]]);

        foreach ($history as $leg) {
            $timeline->push(['at' => $leg->landed_at, 'kind' => 'landed', 'text' => "Landed at {$leg->arr} on {$leg->callsign} ({$leg->dep} → {$leg->arr}".($leg->aircraft_icao ? ", {$leg->aircraft_icao}" : '').').']);
        }

        foreach ($events as $event) {
            // Shown by the boarding decision's own line instead, with the reason
            if ($event->type === PassengerEvent::BOARDED && $event->boarding_decision_id !== null) {
                continue;
            }

            $timeline->push(['at' => $event->created_at, 'kind' => $event->type, 'text' => $event->detail, 'decision_id' => $event->boarding_decision_id]);
        }

        foreach ($this->waitingSpells($passenger, $history, $events, $origin) as $spell) {
            foreach ($this->decisionsInSpell($passenger, $spell, $events) as $row) {
                $timeline->push($row);
            }
        }

        $timeline = $this->collapseRepeats($timeline->sortBy(fn (array $row) => [$row['at']?->getTimestamp() ?? 0, $this->kindOrder($row['kind'])])->values());

        $icaos = array_values(array_unique([$origin, $passenger->destination_icao, $passenger->current_icao, ...$history->pluck('arr')->all()]));
        $airportNames = Airport::whereIn('icao', $icaos)->pluck('name', 'icao');

        // Where a waiting passenger would fly next, in boarding's order of choice
        $options = $passenger->status === 'waiting'
            ? $passengerOptions->assess($passenger->current_icao, $passenger->destination_icao, $history->count())
            : null;

        return view('console.passenger', compact('passenger', 'history', 'origin', 'timeline', 'airportNames', 'options'));
    }

    /**
     * When and where the passenger was waiting, with how many flights they had taken by then - the only stretches
     * in which a boarding decision at that airport was about them. A spell starts when they were generated, landed
     * short of their destination, or were put back on the ground, and ends when they boarded (or, for boardings from
     * before boarded events were recorded, when their next flight took off), were stranded, or now.
     *
     * @return array<int, array{icao: string, from: Carbon, to: Carbon, legs: int}>
     */
    private function waitingSpells(Passenger $passenger, Collection $history, Collection $events, string $origin): array
    {
        $starts = [['at' => $passenger->generated_at, 'icao' => $origin]];
        $boardedFrom = $origin;

        foreach ($history as $leg) {
            if ($leg->arr !== $passenger->destination_icao) {
                $starts[] = ['at' => $leg->landed_at, 'icao' => $leg->arr];
            }
        }

        // Put back down where they boarded: the airport of the spell they boarded in
        foreach ($events->where('type', PassengerEvent::RETURNED) as $event) {
            $boardedFrom = $event->icao ?? $this->airportAt($starts, $event->created_at) ?? $origin;
            $starts[] = ['at' => $event->created_at, 'icao' => $boardedFrom];
        }

        $ends = $events->whereIn('type', [PassengerEvent::BOARDED, PassengerEvent::STRANDED])->pluck('created_at')
            ->merge($history->pluck('departed_at')->filter())
            ->filter()
            ->sort()
            ->values();

        usort($starts, fn ($a, $b) => $a['at'] <=> $b['at']);
        $spells = [];

        foreach ($starts as $start) {
            if ($start['at'] === null) {
                continue;
            }

            $end = $ends->first(fn (Carbon $at) => $at->gte($start['at'])) ?? now();
            $legs = $history->filter(fn ($leg) => $leg->landed_at !== null && $leg->landed_at->lte($start['at']))->count();

            $spells[] = ['icao' => $start['icao'], 'from' => $start['at'], 'to' => $end, 'legs' => $legs];
        }

        return $spells;
    }

    /** @param  array<int, array{at: ?Carbon, icao: string}>  $starts */
    private function airportAt(array $starts, Carbon $at): ?string
    {
        $icao = null;

        foreach ($starts as $start) {
            if ($start['at'] !== null && $start['at']->lte($at)) {
                $icao = $start['icao'];
            }
        }

        return $icao;
    }

    /**
     * Every boarding decision at the spell's airport while they waited, as this passenger's own outcome.
     *
     * @param  array{icao: string, from: Carbon, to: Carbon, legs: int}  $spell
     * @return array<int, array<string, mixed>>
     */
    private function decisionsInSpell(Passenger $passenger, array $spell, Collection $events): array
    {
        $boardedBy = $events->where('type', PassengerEvent::BOARDED)->pluck('boarding_decision_id')->filter()->flip();

        $decisions = BoardingDecision::where('dep', $spell['icao'])
            ->whereBetween('decided_at', [$spell['from'], $spell['to']])
            ->orderByDesc('decided_at')
            ->limit(self::DECISIONS_PER_SPELL)
            ->get();

        $rows = [];

        foreach ($decisions as $decision) {
            $group = $decision->groupFor($passenger->destination_icao, $spell['legs']);
            $flight = "{$decision->callsign} {$decision->dep} → {$decision->arr}";

            if (isset($boardedBy[$decision->id])) {
                $kind = 'decision-boarded';
                $text = "Boarded {$flight}. ".($group['detail'] ?? '');
            } elseif ($group === null) {
                $kind = 'decision-none';
                $text = "{$flight} locked; not in its record of who was waiting.";
            } elseif ($group['outcome'] === 'this') {
                $wanted = $group['terminus'] ? $decision->wanted_terminus : $decision->wanted_connection;
                $kind = 'decision-noseat';
                $text = "Wanted {$flight} but didn't get a seat ({$wanted} wanted it ".($group['terminus'] ? 'to fly direct' : 'to connect').", {$decision->seats} seats, {$decision->boarded} boarded). {$group['detail']}";
            } elseif ($group['outcome'] === 'other') {
                $kind = 'decision-other';
                $text = "Passed on {$flight}: preferred {$group['pick_callsign']} to {$group['pick_arr']}. {$group['detail']}";
            } else {
                $kind = 'decision-none';
                $text = "Passed on {$flight}. {$group['detail']}";
            }

            $rows[] = [
                'at' => $decision->decided_at,
                'kind' => $kind,
                'text' => $text,
                'decision_id' => $decision->id,
                'repeat_key' => $kind === 'decision-none' ? ($group['reason'] ?? 'missing').'|'.($group['detail'] ?? '') : null,
                'callsign' => $decision->callsign,
            ];
        }

        if ($decisions->count() === self::DECISIONS_PER_SPELL) {
            $rows[] = ['at' => $spell['from'], 'kind' => 'note', 'text' => 'Only the latest '.self::DECISIONS_PER_SPELL." decisions at {$spell['icao']} in this wait are shown."];
        }

        return $rows;
    }

    /**
     * Back-to-back flights passed on for the same reason (e.g. a hub's every departure while holding out for a
     * direct flight) are shown as one line, so the turning points stand out.
     */
    private function collapseRepeats(Collection $timeline): Collection
    {
        $out = [];

        foreach ($timeline as $row) {
            $last = $out === [] ? null : $out[count($out) - 1];

            if (($row['repeat_key'] ?? null) !== null && $last !== null && ($last['repeat_key'] ?? null) === $row['repeat_key']) {
                $out[count($out) - 1]['repeats'][] = $row;

                continue;
            }

            $row['repeats'] = [];
            $out[] = $row;
        }

        return collect($out);
    }

    /** Within the same second: generated, landed, put back down, then decisions, then boarded/stranded. */
    private function kindOrder(string $kind): int
    {
        return match ($kind) {
            'generated' => 0,
            'landed' => 1,
            PassengerEvent::RETURNED => 2,
            PassengerEvent::BOARDED, PassengerEvent::STRANDED => 4,
            default => 3,
        };
    }
}
