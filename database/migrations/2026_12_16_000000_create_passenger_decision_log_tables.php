<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The passenger decision console's records (see App\Models\BoardingDecision and App\Models\PassengerEvent).
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per boarding lock: the flight, every flight it was weighed against, and what each group of
        // waiting passengers (same destination, same flights taken) decided and why.
        Schema::create('boarding_decisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('flight_session_id')->nullable()->index();
            $table->unsignedInteger('cid')->nullable();
            $table->string('callsign');
            $table->string('dep');
            $table->string('arr')->nullable();
            $table->string('aircraft_icao')->nullable();
            $table->unsignedInteger('seats')->default(0);
            $table->unsignedInteger('waiting')->default(0);
            $table->unsignedInteger('wanted_terminus')->default(0);
            $table->unsignedInteger('wanted_connection')->default(0);
            $table->unsignedInteger('boarded')->default(0);
            $table->json('candidates');
            $table->json('groups');
            // Nullable, not NOT NULL: MariaDB would otherwise give the first NOT NULL timestamp an
            // ON UPDATE CURRENT_TIMESTAMP (see the passengers migration).
            $table->timestamp('decided_at')->nullable()->index();

            $table->index(['dep', 'decided_at']);
            $table->index(['callsign', 'decided_at']);
        });

        // Things that happened to one passenger that no other table records: boarded (with the decision that
        // boarded them), returned to the ground, stranded.
        Schema::create('passenger_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('passenger_id')->index();
            $table->string('type', 24);
            $table->string('icao')->nullable();
            $table->unsignedBigInteger('boarding_decision_id')->nullable()->index();
            $table->string('detail', 500)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passenger_events');
        Schema::dropIfExists('boarding_decisions');
    }
};
