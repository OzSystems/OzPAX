<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Services\PassengerBoardingEngine;
use App\Services\TrafficGraphService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;

/**
 * Strands waiting passengers who haven't moved in expiry_days, or whose
 * destination can no longer be reached from where they are under today's
 * rules (boarding would never take them anyway). Strandings hold back future
 * generation at that airport.
 */
class ExpireStrandedPassengers implements ShouldQueue
{
    use Queueable;

    public $timeout = 60;

    public $tries = 1;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('expire-stranded-passengers'))->dontRelease()->expireAfter(60)];
    }

    public function handle(TrafficGraphService $graph, PassengerBoardingEngine $boardingEngine): void
    {
        $graph->refresh();

        $recovered = $boardingEngine->recoverOrphanedBoarded();

        if ($recovered > 0) {
            ActivityLog::record('ExpireStrandedPassengers', "Returned {$recovered} orphaned 'boarded' passengers (flight session gone) to their origin.", [], 'warning');
        }

        $now = Carbon::now();
        $timedOut = 0;
        $unreachable = 0;

        // Event passengers have no route history to check and their own end (GenerateEventPassengers cancels them).
        // A thousand at a time: there can be too many waiting to hold in memory at once.
        Passenger::where('status', 'waiting')->whereNull('vatsim_event_id')
            ->select(['id', 'current_icao', 'destination_icao', 'expires_at'])
            ->chunkById(1000, function ($passengers) use ($graph, $now, &$timedOut, &$unreachable) {
                foreach ($passengers as $passenger) {
                    $isTimedOut = $passenger->expires_at !== null && $passenger->expires_at <= $now;
                    $isUnreachable = $passenger->current_icao !== $passenger->destination_icao
                        && $graph->widestPath($passenger->current_icao, $passenger->destination_icao) <= 0;

                    if (! $isTimedOut && ! $isUnreachable) {
                        continue;
                    }

                    $passenger->update(['status' => 'stranded']);

                    PassengerEvent::record([$passenger->id], PassengerEvent::STRANDED, $passenger->current_icao, $isTimedOut
                        ? 'No flight in '.config('passengers.expiry_days')." days at {$passenger->current_icao}, so stranded."
                        : "No route from {$passenger->current_icao} to {$passenger->destination_icao} any more, so stranded.");

                    $isTimedOut ? $timedOut++ : $unreachable++;
                }
            });

        ActivityLog::record('ExpireStrandedPassengers', sprintf(
            'Stranded %d passengers (%d timed out, %d had an unreachable destination).',
            $timedOut + $unreachable,
            $timedOut,
            $unreachable
        ), ['timed_out' => $timedOut, 'unreachable' => $unreachable]);
    }
}
