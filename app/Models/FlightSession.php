<?php

namespace App\Models;

use App\Jobs\RecordVatsimFlights;
use App\Support\GreatCircle;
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
        'diverted_from',
        'aircraft_icao',
        'lat',
        'lon',
        'altitude',
        'groundspeed',
        'heading',
        'relevant',
        'status',
        'departed_at',
        'landed_at',
        'landed_icao',
        'stationary_since',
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
        'landed_at' => 'datetime',
        'stationary_since' => 'datetime',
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

    /**
     * What the flight is doing: airborne, diverting, taxiing (landed, passengers still on board), diverted (parked), closed, boarding, arrived or ground (parked
     * anywhere else). After a landing the old plan stays filed, so a parked aircraft is only boarding if it's at its
     * departure: at its arrival, it has arrived.
     */
    public function phase(?Airport $arrival): string
    {
        if ($this->status === 'airborne') {
            return $this->diverted_from !== null ? 'diverting' : 'airborne';
        }

        return match (true) {
            $this->landed_at !== null => 'taxiing',
            $this->diverted_from !== null => 'diverted',
            $this->boarding_locked_at !== null => 'closed',
            $this->isBoarding() => 'boarding',
            $this->isAt($arrival) => 'arrived',
            default => 'ground',
        };
    }

    /** The phase in words. */
    public function stateLabel(?Airport $arrival): string
    {
        return match ($this->phase($arrival)) {
            'airborne' => 'In the air'.($this->altitude ? ' at '.number_format($this->altitude).' ft' : ''),
            'diverting' => 'Diverting',
            'taxiing' => 'Taxiing in',
            'diverted' => 'Arrived at Diversion Airport',
            'closed' => 'Doors closed',
            'boarding' => 'Boarding',
            'arrived' => 'Arrived',
            'ground' => 'On the ground',
        };
    }

    /** Parked at its departure with the doors open, so waiting passengers can still board. */
    public function isBoarding(): bool
    {
        return $this->status === 'on_ground' && $this->connected_on_ground && $this->boarding_locked_at === null && $this->diverted_from === null;
    }

    private function isAt(?Airport $airport): bool
    {
        return $airport !== null && $this->lat !== null && $this->lon !== null
            && GreatCircle::distanceNm((float) $this->lat, (float) $this->lon, (float) $airport->lat, (float) $airport->lon)
                <= RecordVatsimFlights::AIRPORT_PROXIMITY_RADIUS_NM;
    }

    public function boardedPassengers(): HasMany
    {
        return $this->hasMany(Passenger::class, 'boarded_flight_session_id');
    }
}
