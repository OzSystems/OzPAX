<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visits to the public pages, counted at most once per browser per page per hour (App\Http\Middleware\CountPageVisit),
 * for the console. Counts only - nothing about who visited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_visits', function (Blueprint $table) {
            $table->id();
            $table->string('page', 32);
            // The start of the hour the visits fell in. Nullable, not NOT NULL: see the passengers migration on
            // MariaDB's ON UPDATE CURRENT_TIMESTAMP for the first NOT NULL timestamp.
            $table->timestamp('hour')->nullable();
            $table->unsignedInteger('visits')->default(0);

            $table->unique(['page', 'hour']);
            $table->index('hour');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_visits');
    }
};
