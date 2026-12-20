<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Airport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sorts every airport into tiers 1-5 by movements over the trailing window.
 */
class CalculateAirportTiers implements ShouldQueue
{
    use Queueable;

    public $timeout = 120;

    public $tries = 1;

    // Tier 1 is reserved for Australia's four primary international
    // gateways, regardless of their movement count.
    private const TIER_1_ICAOS = ['YMML', 'YSSY', 'YBBN', 'YPPH'];

    // Also the Recent map's window.
    public const WINDOW_WEEKS = 8;

    // Fewest movements for each tier, first match from the top. Tier 1 is the reserved list.
    private const TIER_2_MIN_MOVEMENTS = 600;

    private const TIER_3_MIN_MOVEMENTS = 100;

    private const TIER_4_MIN_MOVEMENTS = 20;

    public function handle(): void
    {
        $since = Carbon::now()->subWeeks(self::WINDOW_WEEKS);

        $depCounts = DB::table('flights')
            ->where('landed_at', '>=', $since)
            ->whereNotNull('dep')
            ->select('dep', DB::raw('count(*) as cnt'))
            ->groupBy('dep')
            ->pluck('cnt', 'dep');

        $arrCounts = DB::table('flights')
            ->where('landed_at', '>=', $since)
            ->whereNotNull('arr')
            ->select('arr', DB::raw('count(*) as cnt'))
            ->groupBy('arr')
            ->pluck('cnt', 'arr');

        // The reserved Tier 1 airports, even with no movements. As strings: a code filed as digits (1630) comes back
        // from the array keys as a number, and MySQL comparing icao to a number refuses the update below.
        $icaos = $depCounts->keys()->merge($arrCounts->keys())->merge(self::TIER_1_ICAOS)->map(fn ($icao) => (string) $icao)->unique()->values();

        $now = Carbon::now();
        $tierCounts = array_fill(1, 5, 0);
        $changes = [];

        foreach (Airport::whereIn('icao', $icaos)->get() as $airport) {
            $movements = ($depCounts[$airport->icao] ?? 0) + ($arrCounts[$airport->icao] ?? 0);
            $tier = $this->tierFor($airport->icao, $movements);

            if ($airport->tier !== $tier) {
                $changes[] = ['icao' => $airport->icao, 'name' => $airport->name, 'from' => $airport->tier, 'to' => $tier, 'movements' => $movements];
            }

            $airport->update([
                'movements_8w' => $movements,
                'tier' => $tier,
                'tier_calculated_at' => $now,
            ]);

            $tierCounts[$tier]++;
        }

        // No movements in the window: bottom tier.
        $stale = Airport::whereNotIn('icao', $icaos)
            ->where(fn ($q) => $q->where('movements_8w', '!=', 0)->orWhere('tier', '!=', 5));
        $staleCount = $stale->count();

        foreach ((clone $stale)->where('tier', '!=', 5)->get(['icao', 'name', 'tier']) as $airport) {
            $changes[] = ['icao' => $airport->icao, 'name' => $airport->name, 'from' => $airport->tier, 'to' => 5, 'movements' => 0];
        }

        $stale->update(['movements_8w' => 0, 'tier' => 5, 'tier_calculated_at' => $now]);
        $tierCounts[5] += $staleCount;

        // Up to the busiest tiers first, then the busiest airports
        usort($changes, fn (array $a, array $b) => [$a['to'], $b['movements']] <=> [$b['to'], $a['movements']]);
        $up = count(array_filter($changes, fn (array $c) => $c['from'] !== null && $c['to'] < $c['from']));

        ActivityLog::record('CalculateAirportTiers', sprintf(
            '%d airports had movements in the trailing %d weeks, %d reset to tier 5 - tier counts %s. %s',
            $icaos->count(),
            self::WINDOW_WEEKS,
            $staleCount,
            json_encode($tierCounts),
            $changes === [] ? 'No tier changes.' : count($changes).' tier change(s): '.$up.' up, '.(count($changes) - $up).' down or new.'
        ), array_filter([
            'tier_counts' => $tierCounts,
            'tier_changes' => array_slice($changes, 0, 500),
        ]));
    }

    private function tierFor(string $icao, int $movements): int
    {
        if (in_array($icao, self::TIER_1_ICAOS, true)) {
            return 1;
        }

        return match (true) {
            $movements >= self::TIER_2_MIN_MOVEMENTS => 2,
            $movements >= self::TIER_3_MIN_MOVEMENTS => 3,
            $movements >= self::TIER_4_MIN_MOVEMENTS => 4,
            default => 5,
        };
    }
}
