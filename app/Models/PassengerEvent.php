<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Something that happened to a passenger that no other table records - for the passenger decision console.
 * Flights flown are in passenger_flight_history, and why a passenger did or didn't board a flight is in
 * boarding_decisions.
 */
class PassengerEvent extends Model
{
    use MassPrunable;

    public const BOARDED = 'boarded';

    public const RETURNED = 'returned';

    public const STRANDED = 'stranded';

    /** Their pilot dropped off the network and came back within the grace period, so they stayed on board. */
    public const RECONNECTED = 'reconnected';

    /** A VATSIM event passenger still on the ground when their event's window closed, or whose event was called off. */
    public const CANCELLED = 'cancelled';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * One event for each of these passengers, in one insert.
     *
     * @param  iterable<int>  $passengerIds
     */
    public static function record(iterable $passengerIds, string $type, ?string $icao, string $detail, ?int $boardingDecisionId = null, ?Carbon $at = null): void
    {
        $at ??= now();
        $rows = [];

        foreach ($passengerIds as $id) {
            $rows[] = [
                'passenger_id' => $id,
                'type' => $type,
                'icao' => $icao,
                'boarding_decision_id' => $boardingDecisionId,
                'detail' => mb_substr($detail, 0, 500),
                'created_at' => $at,
            ];
        }

        // The console's record must never stop passengers moving.
        try {
            foreach (array_chunk($rows, 500) as $chunk) {
                static::insert($chunk);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(config('passengers.decision_log_days')));
    }
}
