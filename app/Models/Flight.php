<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Flight extends Model
{
    protected $fillable = [
        'cid',
        'callsign',
        'dep',
        'arr',
        'original_dep',
        'original_arr',
        'aircraft_icao',
        'logon_time',
        'departed_at',
        'connected_on_ground',
        'landed_at',
    ];

    protected $casts = [
        'logon_time' => 'datetime',
        'departed_at' => 'datetime',
        'connected_on_ground' => 'boolean',
        'landed_at' => 'datetime',
    ];

    /** One row per passenger carried on this flight (written on landing by PassengerBoardingEngine). */
    public function passengerLegs(): HasMany
    {
        return $this->hasMany(PassengerFlightHistory::class);
    }
}
