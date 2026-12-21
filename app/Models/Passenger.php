<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Passenger extends Model
{
    /**
     * Statuses whose itinerary is over: arrived, given up on (ExpireStrandedPassengers), or cleared by a Lead
     * Developer (AdminController). Everything else is still under way.
     */
    public const ENDED_STATUSES = ['completed', 'stranded', 'cancelled'];

    protected $fillable = [
        'name_id',
        'origin_icao',
        'destination_icao',
        'current_icao',
        'status',
        'boarded_flight_session_id',
        'vatsim_event_id',
        'boardable_from',
        'generated_at',
        'last_movement_at',
        'expires_at',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'last_movement_at' => 'datetime',
        'expires_at' => 'datetime',
        'boardable_from' => 'datetime',
    ];

    public function name(): BelongsTo
    {
        return $this->belongsTo(PassengerName::class, 'name_id');
    }

    public function boardedSession(): BelongsTo
    {
        return $this->belongsTo(FlightSession::class, 'boarded_flight_session_id');
    }

    public function vatsimEvent(): BelongsTo
    {
        return $this->belongsTo(VatsimEvent::class);
    }

    /**
     * Waiting passengers who may board now: everyone but event passengers outside their event's boarding window.
     *
     * @param  Builder<Passenger>  $query
     */
    public function scopeBoardableNow($query, ?Carbon $now = null): void
    {
        $now ??= now();

        $query->where(fn ($q) => $q->whereNull('vatsim_event_id')
            ->orWhere(fn ($q) => $q->where('boardable_from', '<=', $now)->where('expires_at', '>', $now)));
    }

    public function history(): HasMany
    {
        return $this->hasMany(PassengerFlightHistory::class);
    }
}
