<?php

namespace App\Models;

use App\Jobs\RecordVatsimFlights;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class FlightSession extends Model
{
    protected $fillable = [
        'cid',
        'callsign',
        'logon_time',
        'dep',
        'arr',
        'aircraft_icao',
        'lat',
        'lon',
        'altitude',
        'groundspeed',
        'heading',
        'relevant',
        'status',
        'departed_at',
        'connected_on_ground',
        'boarding_locked_at',
        'last_seen_at',
    ];

    protected $casts = [
        'logon_time' => 'datetime',
        'lat' => 'decimal:6',
        'lon' => 'decimal:6',
        'relevant' => 'boolean',
        'departed_at' => 'datetime',
        'connected_on_ground' => 'boolean',
        'boarding_locked_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    /**
     * Only those in the last poll. A pilot who has left keeps their session for the reconnect grace period, so their
     * passengers stay on board, but they aren't on the network.
     */
    public function scopeOnNetwork(Builder $query): void
    {
        $lastPoll = Cache::get(RecordVatsimFlights::LAST_POLL_KEY)['at'] ?? null;

        $query->when($lastPoll !== null, fn (Builder $q) => $q->where('last_seen_at', '>=', $lastPoll));
    }

    public function boardedPassengers(): HasMany
    {
        return $this->hasMany(Passenger::class, 'boarded_flight_session_id');
    }
}
