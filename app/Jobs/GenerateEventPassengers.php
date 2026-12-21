<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\VatsimEvent;
use App\Services\EventTrips;
use App\Services\PassengerNamePool;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Passengers for VATSIM events in the division, every 15 minutes:
 *
 * 1. Reads the events from my.vatsim.net, as OzServer does: organised by the division, not controller examinations.
 *    An event that disappears before it starts is called off. An empty or failed feed changes nothing.
 * 2. Cancels event passengers still on the ground once their window has closed (events.cancel_hours_after the end),
 *    or whose event or trip has gone. Anyone boarded stays on their flight.
 * 3. From events.generate_hours_before the start, builds each trip (EventTrips) up towards its target in 15-minute
 *    steps, all of it by the time boarding opens. From then until the end, events.replenish of those who have left
 *    on each trip are made again, so the airports don't run dry mid-event.
 *
 * Event passengers are direct only, can board from events.board_minutes_before the start, and sit outside the
 * normal caps (they have events.cap of their own).
 */
class GenerateEventPassengers implements ShouldQueue
{
    use Queueable;

    public const FEED_URL = 'https://my.vatsim.net/api/v2/events/view/division/';

    public $timeout = 300;

    public $tries = 1;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('generate-event-passengers'))->dontRelease()->expireAfter(600)];
    }

    public function handle(EventTrips $tripsFor, PassengerNamePool $namePool): void
    {
        $now = Carbon::now();
        $sync = $this->sync($tripsFor, $now);
        $cancelled = $this->cancel($now);
        $made = $this->generate($namePool, $now);

        $lines = [];

        if ($sync === null) {
            $lines[] = 'Could not read the VATSIM events feed, so used the events already known.';
        } else {
            $lines[] = sprintf('%d event(s) listed%s.', $sync['listed'], $sync['new'] || $sync['moved'] || $sync['called_off']
                ? ' ('.implode(', ', array_filter([
                    $sync['new'] ? count($sync['new']).' new' : null,
                    $sync['moved'] ? count($sync['moved']).' moved' : null,
                    $sync['called_off'] ? count($sync['called_off']).' called off' : null,
                ])).')'
                : '');
        }

        foreach ($made['events'] as $e) {
            $lines[] = sprintf('%s: made %s, %s of %s now (%d trips).', $e['name'], number_format($e['made']), number_format($e['generated']), number_format($e['target']), $e['trips']);
        }

        if ($made['capped']) {
            $lines[] = 'Event cap of '.number_format(config('passengers.events.cap')).' reached.';
        }

        if ($cancelled > 0) {
            $lines[] = "Cancelled {$cancelled} event passenger(s) still on the ground.";
        }

        ActivityLog::record('GenerateEventPassengers', implode(' ', $lines), [
            'made' => array_sum(array_column($made['events'], 'made')),
            'cancelled' => $cancelled,
            'events' => array_map(fn ($e) => ['name' => $e['name'], 'made' => $e['made'], 'target' => $e['target']], $made['events']),
        ] + ($sync === null ? [] : array_filter(['new' => $sync['new'], 'moved' => $sync['moved'], 'called_off' => $sync['called_off']])), $sync === null ? 'warning' : 'info');
    }

    /**
     * The division's events from the feed; null if it couldn't be read.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function fetch(): ?array
    {
        $division = (string) config('passengers.events.division');

        try {
            $response = Http::timeout(20)->acceptJson()->get(self::FEED_URL.rawurlencode($division));
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data)) {
            return null;
        }

        return array_values(array_filter($data, function ($event) use ($division) {
            if (! is_array($event) || empty($event['id']) || empty($event['name']) || empty($event['start_time']) || empty($event['end_time'])) {
                return false;
            }

            if (preg_match('/examination/i', (string) ($event['type'] ?? ''))) {
                return false;
            }

            return collect($event['organisers'] ?? [])->contains(fn ($o) => strtoupper((string) ($o['division'] ?? '')) === strtoupper($division));
        }));
    }

    /** @return array{listed: int, new: array<int, string>, moved: array<int, string>, called_off: array<int, string>}|null */
    private function sync(EventTrips $tripsFor, Carbon $now): ?array
    {
        $feed = self::fetch();

        if ($feed === null) {
            return null;
        }

        $result = ['listed' => count($feed), 'new' => [], 'moved' => [], 'called_off' => []];

        foreach ($feed as $item) {
            $start = Carbon::parse($item['start_time'])->utc();
            $end = Carbon::parse($item['end_time'])->utc();
            $airports = array_values(array_filter(array_map(fn ($a) => is_array($a) ? strtoupper((string) ($a['icao'] ?? '')) : null, $item['airports'] ?? [])));
            $routes = array_values(array_filter(array_map(fn ($r) => is_array($r) ? [
                'departure' => strtoupper((string) ($r['departure'] ?? '')),
                'arrival' => strtoupper((string) ($r['arrival'] ?? '')),
                'route' => isset($r['route']) ? (string) $r['route'] : null,
            ] : null, $item['routes'] ?? [])));

            $event = VatsimEvent::find($item['id']);
            $moved = $event !== null && (! $event->start_at?->eq($start) || ! $event->end_at?->eq($end));

            if ($event === null) {
                $result['new'][] = $item['name'];
            } elseif ($moved) {
                $result['moved'][] = $item['name'];
            }

            $relisted = $event?->cancelled_at !== null;

            // Which trips: worked out again only when the event's airports or routes change, never from the hour's
            // traffic alone (a one-airport event's busiest routes, a big event's busiest airport) - a trip that
            // dropped out would cancel its passengers. The targets follow the current settings.
            $listed = ['airports' => array_map(fn ($icao) => ['icao' => $icao], $airports), 'routes' => $routes];
            $trips = $event !== null && self::same($event->airports, $listed['airports']) && self::same($event->routes, $listed['routes']) && $event->trips !== []
                ? array_map(fn (array $t) => ['target' => $tripsFor->target($t['dep'], $t['arr'], $start, $end)] + $t, $event->trips)
                : $tripsFor->for($airports, $routes, $start, $end);

            $event ??= new VatsimEvent(['id' => $item['id']]);
            $event->fill([
                'name' => mb_substr((string) $item['name'], 0, 255),
                'link' => isset($item['link']) ? mb_substr((string) $item['link'], 0, 255) : null,
                'banner' => isset($item['banner']) ? mb_substr((string) $item['banner'], 0, 255) : null,
                'short_description' => isset($item['short_description']) ? mb_substr((string) $item['short_description'], 0, 1000) : null,
                'start_at' => $start,
                'end_at' => $end,
                'airports' => array_map(fn ($icao) => ['icao' => $icao], $airports),
                'routes' => $routes,
                'trips' => $trips,
                'cancelled_at' => null,
                'synced_at' => $now,
            ]);
            // Called off and listed again: the passengers it had were cancelled, so it fills up again from nothing
            $event->generated = $relisted ? [] : ($event->generated ?? []);
            $event->save();

            // Moved: those already made keep their trip, on the new times
            if ($moved) {
                Passenger::where('vatsim_event_id', $event->id)->whereIn('status', ['waiting', 'boarded'])->update([
                    'boardable_from' => $event->boardableFrom(),
                    'expires_at' => $event->cancelsAt(),
                ]);
            }
        }

        // Gone from the feed before it started: called off. One that has started may simply have dropped off the list.
        if ($feed !== []) {
            $calledOff = VatsimEvent::whereNotIn('id', array_column($feed, 'id'))->whereNull('cancelled_at')->where('start_at', '>', $now)->get();

            foreach ($calledOff as $event) {
                $event->update(['cancelled_at' => $now]);
                $result['called_off'][] = $event->name;
            }
        }

        return $result;
    }

    /** The same list, whatever order each entry's keys come back in (MySQL's JSON columns sort them). */
    private static function same(?array $a, ?array $b): bool
    {
        $sorted = fn (?array $list) => array_map(function ($item) {
            if (is_array($item)) {
                ksort($item);
            }

            return $item;
        }, $list ?? []);

        return $sorted($a) === $sorted($b);
    }

    /** Event passengers on the ground whose window has closed, or whose event or trip is gone. */
    private function cancel(Carbon $now): int
    {
        $cancelled = 0;

        $expired = Passenger::whereNotNull('vatsim_event_id')->where('status', 'waiting')->where('expires_at', '<=', $now)->pluck('id');
        $cancelled += $this->cancelIds($expired->all(), 'Their event finished '.config('passengers.events.cancel_hours_after').' hours ago, so their trip is cancelled.');

        foreach (VatsimEvent::whereNotNull('cancelled_at')->whereHas('passengers', fn ($q) => $q->where('status', 'waiting'))->get() as $event) {
            $ids = $event->passengers()->where('status', 'waiting')->pluck('id');
            $cancelled += $this->cancelIds($ids->all(), "{$event->name} was called off, so their trip is cancelled.");
        }

        // A trip taken out of an event (its routes changed): those who haven't flown yet go
        foreach (VatsimEvent::whereNull('cancelled_at')->where('end_at', '>', $now->copy()->subHours((int) config('passengers.events.cancel_hours_after')))->get() as $event) {
            $trips = collect($event->trips)->map(fn ($t) => $t['dep'].'|'.$t['arr'])->flip();
            $ids = $event->passengers()->where('status', 'waiting')->whereDoesntHave('history')->get(['id', 'origin_icao', 'destination_icao'])
                ->reject(fn (Passenger $p) => $trips->has($p->origin_icao.'|'.$p->destination_icao))
                ->pluck('id');
            $cancelled += $this->cancelIds($ids->all(), "Their trip is no longer part of {$event->name}, so it's cancelled.");
        }

        return $cancelled;
    }

    /** @param  array<int, int>  $ids */
    private function cancelIds(array $ids, string $why): int
    {
        $count = 0;

        foreach (array_chunk($ids, 1000) as $chunk) {
            // Only those still waiting: anyone seated since keeps their flight, and their history doesn't say cancelled
            $cancelled = DB::transaction(function () use ($chunk) {
                $still = Passenger::whereIn('id', $chunk)->where('status', 'waiting')->lockForUpdate()->pluck('id')->all();
                Passenger::whereIn('id', $still)->update(['status' => 'cancelled']);

                return $still;
            });

            PassengerEvent::record($cancelled, PassengerEvent::CANCELLED, null, $why);
            $count += count($cancelled);
        }

        return $count;
    }

    /** @return array{events: array<int, array{name: string, made: int, generated: int, target: int, trips: int}>, capped: bool} */
    private function generate(PassengerNamePool $namePool, Carbon $now): array
    {
        $hours = max(1, (int) config('passengers.events.generate_hours_before'));
        $headroom = (int) config('passengers.events.cap')
            - Passenger::whereNotNull('vatsim_event_id')->whereNotIn('status', Passenger::ENDED_STATUSES)->count();
        $result = ['events' => [], 'capped' => false];

        $events = VatsimEvent::whereNull('cancelled_at')
            ->where('start_at', '<=', $now->copy()->addHours($hours))
            ->where('end_at', '>', $now)
            ->orderBy('start_at')
            ->get();

        $replenish = max(0.0, min(1.0, (float) config('passengers.events.replenish')));

        foreach ($events as $event) {
            // Built up in 15-minute steps from generateFrom, the whole target in place by the time boarding opens
            $steps = max(1, (int) ceil($event->generateFrom()->diffInMinutes($event->boardableFrom(), true) / 15));
            $share = min(1, (floor($event->generateFrom()->diffInMinutes($now, false) / 15) + 1) / $steps);

            if ($share <= 0) {
                continue;
            }

            // Once boarding opens and until the end, a share of those who have left each trip are made again
            $left = $replenish > 0 && $now->gte($event->boardableFrom()) ? $this->leftByTrip($event) : [];

            $generated = $event->generated ?? [];
            $made = 0;

            foreach ($event->trips as $trip) {
                $key = $trip['dep'].'|'.$trip['arr'];
                $want = (int) ceil($trip['target'] * $share) + (int) floor(($left[$key] ?? 0) * $replenish) - (int) ($generated[$key] ?? 0);
                $want = min($want, $headroom);

                if ($want <= 0) {
                    $result['capped'] = $result['capped'] || $headroom <= 0;

                    continue;
                }

                $this->insert($event, $trip, $want, $namePool, $now);
                $generated[$key] = (int) ($generated[$key] ?? 0) + $want;
                $headroom -= $want;
                $made += $want;
            }

            $event->update(['generated' => $generated]);

            $result['events'][] = [
                'name' => $event->name,
                'made' => $made,
                'generated' => array_sum($generated),
                'target' => array_sum(array_column($event->trips, 'target')),
                'trips' => count($event->trips),
            ];
        }

        return $result;
    }

    /**
     * The event's passengers who have left on their trip so far (boarded or flown), by trip: where their first flight
     * left from, or where they're boarded from.
     *
     * @return array<string, int>
     */
    private function leftByTrip(VatsimEvent $event): array
    {
        $firstLegIds = DB::table('passenger_flight_history as fh')
            ->join('passengers as ep', 'ep.id', '=', 'fh.passenger_id')
            ->where('ep.vatsim_event_id', $event->id)
            ->select(DB::raw('min(fh.id) as id'))
            ->groupBy('fh.passenger_id');
        $firstDep = DB::table('passenger_flight_history as first')
            ->joinSub($firstLegIds, 'fl', 'fl.id', '=', 'first.id')
            ->select('first.passenger_id', 'first.dep');

        // Each passenger's trip first, then counted: grouping on plain columns, as MySQL's ONLY_FULL_GROUP_BY wants
        // (it merges h into this query, so a coalesce in GROUP BY no longer matches the one selected)
        $left = DB::table('passengers as p')
            ->leftJoinSub($firstDep, 'h', 'h.passenger_id', '=', 'p.id')
            ->where('p.vatsim_event_id', $event->id)
            ->where(fn ($q) => $q->where('p.status', 'boarded')->orWhereNotNull('h.dep'))
            ->select([DB::raw('coalesce(h.dep, p.current_icao) as trip_dep'), 'p.destination_icao as trip_arr']);

        return DB::query()->fromSub($left, 'l')
            ->groupBy('l.trip_dep', 'l.trip_arr')
            ->get(['l.trip_dep', 'l.trip_arr', DB::raw('count(*) as n')])
            ->mapWithKeys(fn ($row) => [$row->trip_dep.'|'.$row->trip_arr => (int) $row->n])
            ->all();
    }

    /** @param  array{dep: string, arr: string}  $trip */
    private function insert(VatsimEvent $event, array $trip, int $count, PassengerNamePool $namePool, Carbon $now): void
    {
        $names = $namePool->pick($count)->pluck('id')->all();
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'name_id' => $names[$i] ?? null,
                'origin_icao' => $trip['dep'],
                'destination_icao' => $trip['arr'],
                'current_icao' => $trip['dep'],
                'status' => 'waiting',
                'vatsim_event_id' => $event->id,
                'boardable_from' => $event->boardableFrom(),
                'generated_at' => $now,
                'last_movement_at' => $now,
                'expires_at' => $event->cancelsAt(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Passenger::insert($chunk);
        }
    }
}
