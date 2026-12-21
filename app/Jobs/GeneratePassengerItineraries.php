<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Airport;
use App\Models\InternationalDestination;
use App\Models\Passenger;
use App\Models\PassengerFlightHistory;
use App\Services\PassengerNamePool;
use App\Services\TrafficGraphService;
use App\Support\GreatCircle;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Generates new passengers: an origin and destination only, never a route
 * (PassengerBoardingEngine finds the journey live, one flight at a time).
 *
 * Each of daily_generation_target draws picks an origin weighted by 8-week
 * traffic × origin_tier_chance × stranding dampening, then a hop bucket
 * (hop_distribution), then a destination within it weighted by traffic score
 * and destination_tier_weight. Sampling per itinerary spreads passengers in
 * proportion to each airport's weight rather than all-or-nothing per airport.
 *
 * Volume is capped globally and per airport (tier_caps, per airport, not per
 * tier). Only VATPAC airports originate passengers: international ones only
 * ever see one leg recorded, so a passenger there would rarely find a flight.
 */
class GeneratePassengerItineraries implements ShouldQueue
{
    use Queueable;

    public $timeout = 300;

    public $tries = 1;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('generate-passenger-itineraries'))->dontRelease()->expireAfter(600)];
    }

    public function handle(TrafficGraphService $graph, PassengerNamePool $namePool): void
    {
        $graph->refresh();

        $now = Carbon::now();
        $expiryDays = config('passengers.expiry_days');

        $airports = Airport::whereNotNull('icao')->get(['icao', 'name', 'tier', 'movements_8w', 'is_vatpac', 'lat', 'lon'])->keyBy('icao');
        $internationalIcaos = InternationalDestination::pluck('icao')->flip()->all();

        $headroomByIcao = $this->computeAirportHeadroom($airports);
        // Event passengers (GenerateEventPassengers) have a cap of their own and don't count here
        $globalHeadroom = config('passengers.global_cap') - Passenger::whereNull('vatsim_event_id')->whereNotIn('status', Passenger::ENDED_STATUSES)->count();

        if ($globalHeadroom <= 0) {
            ActivityLog::record('GeneratePassengerItineraries', 'Global cap of '.number_format(config('passengers.global_cap')).' active passengers already reached, skipping this run.');

            return;
        }

        // Heliports and the like never take part. Non-VATPAC airports can be
        // destinations but never origins.
        $eligibleAirports = $airports->filter(fn (Airport $a) => ! $this->isExcludedAerodromeType($a));

        $origins = $eligibleAirports
            ->filter(fn (Airport $a) => $a->is_vatpac && $a->movements_8w > 0 && ! isset($internationalIcaos[$a->icao]));

        if ($origins->isEmpty()) {
            ActivityLog::record('GeneratePassengerItineraries', 'No eligible origins, nothing to generate.', [], 'warning');

            return;
        }

        $dampeningByIcao = $this->strandingDampening($now);
        $originTierChance = config('passengers.origin_tier_chance');

        // Each origin's draw weight and destination pool, computed once.
        $originWeights = [];
        $originDestinations = [];
        $unreachableOrigins = 0;

        foreach ($origins as $origin) {
            $destinationsByHop = array_map(
                fn (array $bucket) => $this->weightDestinationsByTier($bucket, $eligibleAirports),
                $this->excludeAerodromeTypesAndShortHops($graph->reachableDestinationsByHopCount($origin->icao), $origin, $airports)
            );

            if (array_sum(array_map('count', $destinationsByHop)) === 0) {
                $unreachableOrigins++;

                continue;
            }

            $dampening = $dampeningByIcao[$origin->icao] ?? 1.0;
            $tierChance = $originTierChance[$origin->tier] ?? 1.0;
            $weight = (int) round($origin->movements_8w * $tierChance * $dampening * 1000);

            if ($weight <= 0) {
                continue;
            }

            $originWeights[$origin->icao] = $weight;
            $originDestinations[$origin->icao] = $destinationsByHop;
        }

        if ($originWeights === []) {
            ActivityLog::record('GeneratePassengerItineraries', "No origin had any usable destination ({$unreachableOrigins} origins checked), nothing to generate.", [], 'warning');

            return;
        }

        $target = config('passengers.daily_generation_target');

        $generatedByTier = array_fill(1, 5, 0);
        $fullByTier = array_fill(1, 5, 0);
        $totalGenerated = 0;

        // $target counts draws, not passengers. A draw on a full airport is
        // used up, not redrawn, or full hubs would push their share onto the
        // quiet airports.
        for ($draw = 0; $draw < $target && $globalHeadroom > 0; $draw++) {
            $originIcao = $this->weightedRandomKey($originWeights);

            if ($originIcao === null) {
                break;
            }

            if (($headroomByIcao[$originIcao] ?? 0) <= 0) {
                $fullByTier[$eligibleAirports[$originIcao]->tier ?? 5]++;

                continue;
            }

            $hop = $this->pickHopBucket($originDestinations[$originIcao]);
            $destination = $hop !== null ? $this->weightedRandomKey($originDestinations[$originIcao][$hop]) : null;

            if ($destination === null) {
                continue;
            }

            $name = $namePool->pick(1)->first();

            Passenger::create([
                'name_id' => $name?->id,
                'origin_icao' => $originIcao,
                'destination_icao' => $destination,
                'current_icao' => $originIcao,
                'status' => 'waiting',
                'generated_at' => $now,
                'last_movement_at' => $now,
                'expires_at' => $now->copy()->addDays($expiryDays),
            ]);

            $headroomByIcao[$originIcao]--;
            $generatedByTier[$eligibleAirports[$originIcao]->tier ?? 5]++;
            $globalHeadroom--;
            $totalGenerated++;
        }

        $active = Passenger::whereNull('vatsim_event_id')->whereNotIn('status', Passenger::ENDED_STATUSES)->count();

        ActivityLog::record('GeneratePassengerItineraries', sprintf(
            'Generated %d passengers (tier breakdown %s, draws on full airports %s), %d origins had no usable destination, global active now %d.',
            $totalGenerated,
            json_encode($generatedByTier),
            json_encode($fullByTier),
            $unreachableOrigins,
            $active
        ), [
            'generated' => $totalGenerated,
            'draws' => $target,
            'by_tier' => $generatedByTier,
            'full_by_tier' => $fullByTier,
            'origins' => count($originWeights),
            'origins_without_destination' => $unreachableOrigins,
            'active' => $active,
            'global_cap' => (int) config('passengers.global_cap'),
        ]);
    }

    /**
     * Origin weight multiplier, 1 down to 0.1: one minus the share of recent
     * waits at the airport that ended stranded rather than flying out. A prior
     * of good outcomes stops a few strandings at a quiet field counting as all.
     *
     * @return array<string, float> Keyed by icao; an airport with no strandings is absent (1.0).
     */
    private function strandingDampening(Carbon $now): array
    {
        $since = $now->copy()->subDays(config('passengers.stranding_dampening_window_days'));

        $stranded = Passenger::where('status', 'stranded')
            ->where('updated_at', '>=', $since)
            ->select('current_icao', DB::raw('count(*) as cnt'))
            ->groupBy('current_icao')
            ->pluck('cnt', 'current_icao');

        if ($stranded->isEmpty()) {
            return [];
        }

        $flownOut = PassengerFlightHistory::whereIn('dep', $stranded->keys()->map(fn ($icao) => (string) $icao))
            ->where('landed_at', '>=', $since)
            ->select('dep', DB::raw('count(*) as cnt'))
            ->groupBy('dep')
            ->pluck('cnt', 'dep');

        $prior = config('passengers.stranding_dampening_prior');
        $dampening = [];

        foreach ($stranded as $icao => $count) {
            $share = $count / ($count + (int) ($flownOut[$icao] ?? 0) + $prior);
            $dampening[$icao] = max(0.1, 1 - $share);
        }

        return $dampening;
    }

    /**
     * Heliports and similar, by name (excluded_aerodrome_name_patterns).
     */
    private function isExcludedAerodromeType(Airport $airport): bool
    {
        $name = mb_strtolower((string) $airport->name);

        foreach (config('passengers.excluded_aerodrome_name_patterns') as $pattern) {
            if (str_contains($name, mb_strtolower($pattern))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drops excluded aerodrome types and destinations closer than
     * min_itinerary_distance_nm. Unknown airports are kept.
     *
     * @param  array<int, array<string, int>>  $destinationsByHop
     * @param  Collection<string, Airport>  $airports
     * @return array<int, array<string, int>>
     */
    private function excludeAerodromeTypesAndShortHops(array $destinationsByHop, Airport $origin, $airports): array
    {
        $minDistance = config('passengers.min_itinerary_distance_nm');
        $originLat = (float) $origin->lat;
        $originLon = (float) $origin->lon;

        foreach ($destinationsByHop as $hop => $bucket) {
            $destinationsByHop[$hop] = array_filter($bucket, function ($weight, $icao) use ($airports, $minDistance, $originLat, $originLon) {
                $destination = $airports->get($icao);

                if ($destination === null) {
                    return true;
                }

                if ($this->isExcludedAerodromeType($destination)) {
                    return false;
                }

                $distance = GreatCircle::distanceNm($originLat, $originLon, (float) $destination->lat, (float) $destination->lon);

                return $distance >= $minDistance;
            }, ARRAY_FILTER_USE_BOTH);
        }

        return $destinationsByHop;
    }

    /**
     * Each airport's tier cap minus the passengers waiting there and those
     * boarded with it as origin. Boarded passengers are reserved for because
     * a disconnect sends them back to their origin, which could otherwise
     * push the airport past its cap.
     *
     * @param  Collection<string, Airport>  $airports
     * @return array<string, int> Remaining capacity per airport icao, floored at 0.
     */
    private function computeAirportHeadroom($airports): array
    {
        $waiting = Passenger::query()
            ->where('status', 'waiting')
            ->whereNull('vatsim_event_id')
            ->select('current_icao', DB::raw('count(*) as cnt'))
            ->groupBy('current_icao')
            ->pluck('cnt', 'current_icao');

        $boardedByOrigin = Passenger::query()
            ->where('status', 'boarded')
            ->whereNull('vatsim_event_id')
            ->select('origin_icao', DB::raw('count(*) as cnt'))
            ->groupBy('origin_icao')
            ->pluck('cnt', 'origin_icao');

        $caps = config('passengers.tier_caps');
        $headroom = [];

        foreach ($airports as $icao => $airport) {
            $cap = $caps[$airport->tier] ?? end($caps);
            $occupied = (int) ($waiting[$icao] ?? 0) + (int) ($boardedByOrigin[$icao] ?? 0);
            $headroom[$icao] = max(0, $cap - $occupied);
        }

        return $headroom;
    }

    /**
     * score ^ destination_score_exponent × tier weight. The exponent narrows
     * the gap between a dominant route and the rest (at 0.25, 6× traffic is
     * about 1.6× the weight) so one route doesn't take most passengers.
     * Scaled by 1000 before rounding to an int so small fractional weights
     * don't all round to zero.
     *
     * @param  array<string, int>  $destinations
     * @param  Collection<string, Airport>  $airports
     * @return array<string, int>
     */
    private function weightDestinationsByTier(array $destinations, $airports): array
    {
        $tierWeights = config('passengers.destination_tier_weight');
        $exponent = config('passengers.destination_score_exponent');
        $weighted = [];

        foreach ($destinations as $icao => $weight) {
            $tier = $airports->get($icao)?->tier ?? 5;
            $dampened = $weight ** $exponent;
            $adjusted = (int) round($dampened * ($tierWeights[$tier] ?? 1.0) * 1000);

            if ($adjusted > 0) {
                $weighted[$icao] = $adjusted;
            }
        }

        return $weighted;
    }

    /**
     * Picks a hop count per hop_distribution, skipping empty buckets.
     *
     * @param  array<int, array<string, int>>  $destinationsByHop
     */
    private function pickHopBucket(array $destinationsByHop): ?int
    {
        $weights = config('passengers.hop_distribution');
        $total = 0.0;

        foreach ($weights as $hop => $weight) {
            if (($destinationsByHop[$hop] ?? []) !== []) {
                $total += $weight;
            }
        }

        if ($total <= 0) {
            return null;
        }

        $r = mt_rand() / mt_getrandmax() * $total;
        $cumulative = 0.0;

        foreach ($weights as $hop => $weight) {
            if (($destinationsByHop[$hop] ?? []) === []) {
                continue;
            }

            $cumulative += $weight;

            if ($r <= $cumulative) {
                return $hop;
            }
        }

        // Floating-point rounding can leave $r just above the total.
        foreach (array_reverse(array_keys($weights)) as $hop) {
            if (($destinationsByHop[$hop] ?? []) !== []) {
                return $hop;
            }
        }

        return null;
    }

    /**
     * Weighted random key; null if every weight is zero or less.
     *
     * @param  array<string, int>  $weights
     */
    private function weightedRandomKey(array $weights): ?string
    {
        $total = array_sum($weights);

        if ($total <= 0) {
            return null;
        }

        $r = mt_rand(1, $total);
        $cumulative = 0;

        foreach ($weights as $key => $weight) {
            $cumulative += $weight;

            if ($r <= $cumulative) {
                return $key;
            }
        }

        return array_key_last($weights);
    }
}
