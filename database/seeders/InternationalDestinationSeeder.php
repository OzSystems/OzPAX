<?php

namespace Database\Seeders;

use App\Support\InternationalAirports;
use Illuminate\Database\Seeder;

class InternationalDestinationSeeder extends Seeder
{
    /**
     * Seed the international_destinations table from the standard list (InternationalAirports), creating each
     * airport's row too where we have none - real VATSpy/Airlabs data is never overwritten.
     */
    public function run(): void
    {
        InternationalAirports::addMissing();
    }
}
