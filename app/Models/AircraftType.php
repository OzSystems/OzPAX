<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AircraftType extends Model
{
    // Used when a filed aircraft type has no seeded row.
    public const FALLBACK_MAX_PAX = 150;

    /**
     * Typical seats per type commonly flown in the region. Preferred over the
     * engines database, whose exit-limit figures far overstate real cabins.
     * Also used by AircraftTypeSeeder.
     */
    public const TYPICAL_MAX_PAX = [
        // Regional / GA
        'C172' => ['name' => 'Cessna 172', 'max_pax' => 3],
        'C182' => ['name' => 'Cessna 182', 'max_pax' => 3],
        'C208' => ['name' => 'Cessna 208 Caravan', 'max_pax' => 9],
        'PA28' => ['name' => 'Piper PA-28', 'max_pax' => 3],
        'PA31' => ['name' => 'Piper PA-31 Navajo', 'max_pax' => 7],
        'PA44' => ['name' => 'Piper PA-44 Seminole', 'max_pax' => 3],
        'SR22' => ['name' => 'Cirrus SR22', 'max_pax' => 3],
        'BE20' => ['name' => 'Beechcraft King Air 200', 'max_pax' => 9],
        'BE9L' => ['name' => 'Beechcraft King Air 90', 'max_pax' => 6],
        'GA8' => ['name' => 'GippsAero GA8 Airvan', 'max_pax' => 7],

        // Turboprop regional
        'AT72' => ['name' => 'ATR 72', 'max_pax' => 70],
        'AT76' => ['name' => 'ATR 72-600', 'max_pax' => 70],
        'AT45' => ['name' => 'ATR 42', 'max_pax' => 48],
        'AT46' => ['name' => 'ATR 42-600', 'max_pax' => 48],
        'DH8A' => ['name' => 'Dash 8-100', 'max_pax' => 37],
        'DH8B' => ['name' => 'Dash 8-200', 'max_pax' => 37],
        'DH8C' => ['name' => 'Dash 8-300', 'max_pax' => 50],
        'DH8D' => ['name' => 'Dash 8 Q400', 'max_pax' => 78],
        'SF34' => ['name' => 'Saab 340', 'max_pax' => 34],
        'B350' => ['name' => 'Beechcraft King Air 350', 'max_pax' => 11],

        // Regional jet
        'E170' => ['name' => 'Embraer E170', 'max_pax' => 76],
        'E175' => ['name' => 'Embraer E175', 'max_pax' => 88],
        'E190' => ['name' => 'Embraer E190', 'max_pax' => 106],
        'E195' => ['name' => 'Embraer E195', 'max_pax' => 124],
        'CRJ2' => ['name' => 'Bombardier CRJ200', 'max_pax' => 50],
        'CRJ7' => ['name' => 'Bombardier CRJ700', 'max_pax' => 70],
        'CRJ9' => ['name' => 'Bombardier CRJ900', 'max_pax' => 90],
        'CRJX' => ['name' => 'Bombardier CRJ1000', 'max_pax' => 104],
        'BCS1' => ['name' => 'Airbus A220-100', 'max_pax' => 125],
        'BCS3' => ['name' => 'Airbus A220-300', 'max_pax' => 145],

        // Narrowbody
        'A319' => ['name' => 'Airbus A319', 'max_pax' => 140],
        'A320' => ['name' => 'Airbus A320', 'max_pax' => 180],
        'A321' => ['name' => 'Airbus A321', 'max_pax' => 220],
        'A20N' => ['name' => 'Airbus A320neo', 'max_pax' => 180],
        'A21N' => ['name' => 'Airbus A321neo', 'max_pax' => 220],
        'B737' => ['name' => 'Boeing 737-700', 'max_pax' => 140],
        'B738' => ['name' => 'Boeing 737-800', 'max_pax' => 189],
        'B739' => ['name' => 'Boeing 737-900', 'max_pax' => 220],
        'B38M' => ['name' => 'Boeing 737 MAX 8', 'max_pax' => 189],
        'B39M' => ['name' => 'Boeing 737 MAX 9', 'max_pax' => 220],

        // Widebody
        'A332' => ['name' => 'Airbus A330-200', 'max_pax' => 278],
        'A333' => ['name' => 'Airbus A330-300', 'max_pax' => 300],
        'A339' => ['name' => 'Airbus A330-900neo', 'max_pax' => 300],
        'A346' => ['name' => 'Airbus A340-600', 'max_pax' => 380],
        'A359' => ['name' => 'Airbus A350-900', 'max_pax' => 325],
        'A35K' => ['name' => 'Airbus A350-1000', 'max_pax' => 366],
        'A388' => ['name' => 'Airbus A380-800', 'max_pax' => 500],
        'B703' => ['name' => 'Boeing 707', 'max_pax' => 140],
        'B742' => ['name' => 'Boeing 747-200', 'max_pax' => 400],
        'B744' => ['name' => 'Boeing 747-400', 'max_pax' => 416],
        'B748' => ['name' => 'Boeing 747-8', 'max_pax' => 410],
        'B763' => ['name' => 'Boeing 767-300ER', 'max_pax' => 250],
        'B772' => ['name' => 'Boeing 777-200', 'max_pax' => 314],
        'B77L' => ['name' => 'Boeing 777-200LR', 'max_pax' => 317],
        'B77W' => ['name' => 'Boeing 777-300ER', 'max_pax' => 396],
        'B788' => ['name' => 'Boeing 787-8', 'max_pax' => 242],
        'B789' => ['name' => 'Boeing 787-9', 'max_pax' => 296],
        'B78X' => ['name' => 'Boeing 787-10', 'max_pax' => 330],

        // Freighters (typically 0-2 seats for crew/loadmasters, not payload pax)
        'B77F' => ['name' => 'Boeing 777F', 'max_pax' => 2],
        'B74F' => ['name' => 'Boeing 747-400F', 'max_pax' => 2],
    ];

    /**
     * About how far each type flies with a full cabin, in nautical miles, from published figures for its
     * longer-range versions. The planner leaves out longer flights; a type not listed has no limit.
     */
    public const RANGE_NM = [
        // Regional / GA
        'C172' => 640, 'C182' => 900, 'C208' => 1070, 'PA28' => 600, 'PA31' => 1000, 'PA44' => 800, 'SR22' => 1000,
        'BE20' => 1500, 'BE9L' => 1200, 'B350' => 1550, 'GA8' => 700, 'BE58' => 1300, 'DA42' => 1000, 'DA62' => 1250, 'PC12' => 1800,

        // Turboprop regional
        'AT72' => 760, 'AT76' => 760, 'AT45' => 840, 'AT46' => 730, 'SF34' => 940,
        'DH8A' => 1150, 'DH8B' => 1080, 'DH8C' => 920, 'DH8D' => 1100,

        // Regional jet
        'E170' => 2150, 'E175' => 2200, 'E190' => 2450, 'E195' => 2300,
        'CRJ2' => 1700, 'CRJ7' => 1430, 'CRJ9' => 1550, 'CRJX' => 1650,
        'BCS1' => 3450, 'BCS3' => 3400, 'F70' => 1800, 'F100' => 1700, 'B712' => 2060,

        // Narrowbody
        'A319' => 3700, 'A320' => 3300, 'A321' => 3200, 'A20N' => 3400, 'A21N' => 4000,
        'B733' => 2250, 'B734' => 2100, 'B737' => 3000, 'B738' => 2935, 'B739' => 2950, 'B38M' => 3500, 'B39M' => 3300, 'B752' => 3900,

        // Widebody
        'A332' => 7250, 'A333' => 6350, 'A339' => 7200, 'A343' => 7300, 'A346' => 7800, 'A359' => 8300, 'A35K' => 8700, 'A388' => 8000,
        'B703' => 5000, 'B742' => 6800, 'B744' => 7260, 'B748' => 7730, 'B762' => 6590, 'B763' => 5990, 'B764' => 5625,
        'B772' => 7065, 'B77L' => 8555, 'B77W' => 7370, 'B788' => 7305, 'B789' => 7565, 'B78X' => 6330,

        // Freighters
        'B77F' => 4970, 'B74F' => 4445,
    ];

    protected $fillable = [
        'icao_type',
        'name',
        'max_pax',
        'is_estimate',
    ];

    protected $casts = [
        'max_pax' => 'integer',
        'is_estimate' => 'boolean',
    ];
}
