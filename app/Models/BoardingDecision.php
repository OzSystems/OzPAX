<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One boarding lock, as PassengerBoardingEngine decided it - read by the passenger decision console.
 *
 * Waiting passengers at the same airport with the same destination and the same number of flights already taken
 * always reach the same decision (everything else the decision depends on is shared by the whole lock), so they are
 * stored as one group rather than one row each: an airport can have thousands waiting. A passenger's own decision at
 * this lock is their group's, found with groupFor(). Who won a seat is in passenger_events.
 *
 * candidates: [{session_id, callsign, arr, flights, tier, this, connect}] - connect is null when the flight could be
 *             a connection from here at all, else why not (international, below_hop_tier, weak_leg).
 * groups:     [{dest, legs, count, outcome (this|other|none), pick, pick_callsign, pick_arr, terminus, reason, detail,
 *             scores {session_id, chance: % likely to get there from where it lands, flights: more flights needed} or
 *             {session_id, score: 'farther'} - records from before chances kept a widest-path score instead}]
 */
class BoardingDecision extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'candidates' => 'array',
        'groups' => 'array',
        'decided_at' => 'datetime',
    ];

    /** @return array<string, mixed>|null */
    public function groupFor(string $destination, int $legs): ?array
    {
        foreach ($this->groups as $group) {
            if ($group['dest'] === $destination && (int) $group['legs'] === $legs) {
                return $group;
            }
        }

        return null;
    }

    public function prunable(): Builder
    {
        return static::where('decided_at', '<', now()->subDays(config('passengers.decision_log_days')));
    }
}
