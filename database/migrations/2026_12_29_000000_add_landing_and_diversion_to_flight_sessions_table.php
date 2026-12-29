<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flight_sessions', function (Blueprint $table) {
            // Where the flight was going before it diverted; null if it hasn't. Kept after landing until the pilot
            // refiles or takes off again (see RecordVatsimFlights).
            $table->string('diverted_from', 10)->nullable()->after('arr');
            // Down, with passengers still on board until it has stood still long enough: when and where it landed, and
            // since when it has been stationary
            $table->timestamp('landed_at')->nullable()->after('departed_at');
            $table->string('landed_icao', 10)->nullable()->after('landed_at');
            $table->timestamp('stationary_since')->nullable()->after('landed_icao');
        });
    }

    public function down(): void
    {
        Schema::table('flight_sessions', function (Blueprint $table) {
            $table->dropColumn(['diverted_from', 'landed_at', 'landed_icao', 'stationary_since']);
        });
    }
};
