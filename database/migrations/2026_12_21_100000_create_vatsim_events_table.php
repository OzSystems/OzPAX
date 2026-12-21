<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // VATSIM events in the division (my.vatsim.net), kept by GenerateEventPassengers. The id is VATSIM's own.
        Schema::create('vatsim_events', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('name');
            $table->string('link')->nullable();
            $table->string('banner')->nullable();
            $table->string('short_description', 1000)->nullable();
            $table->timestamp('start_at')->nullable()->index();
            $table->timestamp('end_at')->nullable()->index();
            // As listed: [{icao}] and [{departure, arrival, route}]
            $table->json('airports');
            $table->json('routes');
            // The directed trips passengers are made for: [{dep, arr, route, target}] (VatsimEvent::trips)
            $table->json('trips');
            // Passengers made so far per trip, {"YSSY|YMML": 400}: origin_icao moves on when they land, so it can't be counted from them
            $table->json('generated')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('passengers', function (Blueprint $table) {
            // Set for a passenger made for a VATSIM event: direct trips only, boarding from boardable_from, cancelled
            // at expires_at if they haven't flown. Not counted against the normal caps.
            $table->unsignedBigInteger('vatsim_event_id')->nullable()->after('boarded_flight_session_id')->index();
            $table->timestamp('boardable_from')->nullable()->after('vatsim_event_id');
        });
    }

    public function down(): void
    {
        Schema::table('passengers', function (Blueprint $table) {
            $table->dropIndex(['vatsim_event_id']);
            $table->dropColumn(['vatsim_event_id', 'boardable_from']);
        });

        Schema::dropIfExists('vatsim_events');
    }
};
