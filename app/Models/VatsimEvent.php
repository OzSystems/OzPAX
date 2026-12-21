<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A VATSIM event in the division, from my.vatsim.net (see GenerateEventPassengers). Its passengers start appearing
 * events.generate_hours_before the start, can board from events.board_minutes_before the start, and are cancelled
 * events.cancel_hours_after the end unless they're in the air.
 *
 * @property array<int, array{dep: string, arr: string, route: ?string, target: int}> $trips
 */
class VatsimEvent extends Model
{
    public $incrementing = false;

    protected $guarded = [];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'airports' => 'array',
        'routes' => 'array',
        'trips' => 'array',
        'generated' => 'array',
        'cancelled_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    public function passengers(): HasMany
    {
        return $this->hasMany(Passenger::class);
    }

    public function generateFrom(): Carbon
    {
        return $this->start_at->copy()->subHours((int) config('passengers.events.generate_hours_before'));
    }

    public function boardableFrom(): Carbon
    {
        return $this->start_at->copy()->subMinutes((int) config('passengers.events.board_minutes_before'));
    }

    public function cancelsAt(): Carbon
    {
        return $this->end_at->copy()->addHours((int) config('passengers.events.cancel_hours_after'));
    }

    /** Where it's up to: upcoming (passengers not made yet), building, boarding, running, finished (until cancelsAt) or over. */
    public function phase(?Carbon $now = null): string
    {
        $now ??= now();

        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $now->lt($this->generateFrom()) => 'upcoming',
            $now->lt($this->boardableFrom()) => 'building',
            $now->lt($this->start_at) => 'boarding',
            $now->lt($this->end_at) => 'running',
            $now->lt($this->cancelsAt()) => 'finished',
            default => 'over',
        };
    }
}
