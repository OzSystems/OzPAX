<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Deletes passengers whose itinerary ended (stranded, or cleared by a Lead Developer) more than
 * PurgeUnflownPassengers::days() ago without them ever taking a flight. Nothing reads them after
 * that: holding back an airport for stranding only looks back config('passengers.stranding_dampening_window_days'),
 * and pilots' stats and the roundup only count passengers through the flights they flew
 * (passenger_flight_history). Anyone who flew even one leg is kept, for those stats. Their names were already
 * released when they were stranded.
 *
 * Rows are chosen by status, age and having no flights - never by id range - and deleted by exact id.
 */
class PurgeUnflownPassengers implements ShouldQueue
{
    use Queueable;

    public $timeout = 300;

    public $tries = 1;

    /** How many were deleted - read by AdminController after running it by hand. */
    public int $purged = 0;

    /**
     * config('passengers.purge_unflown_after_days'), but never less than the stranding window - holding back an
     * airport for stranding still counts every stranding inside it.
     */
    public static function days(): int
    {
        return max((int) config('passengers.purge_unflown_after_days'), (int) config('passengers.stranding_dampening_window_days'));
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('purge-unflown-passengers'))->dontRelease()->expireAfter(300)];
    }

    public function handle(): void
    {
        $cutoff = now()->subDays(self::days());

        Passenger::query()
            ->whereIn('status', ['stranded', 'cancelled'])
            ->where('updated_at', '<', $cutoff)
            ->whereDoesntHave('history')
            ->select('id')
            ->chunkById(1000, function ($passengers) {
                $ids = $passengers->pluck('id')->all();

                PassengerEvent::whereIn('passenger_id', $ids)->delete();
                $this->purged += Passenger::whereIn('id', $ids)->delete();
            });

        ActivityLog::record('PurgeUnflownPassengers', "Deleted {$this->purged} passengers who ended over ".self::days().' days ago without flying.');
    }
}
