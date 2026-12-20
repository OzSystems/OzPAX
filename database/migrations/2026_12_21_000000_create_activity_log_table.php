<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the scheduled jobs, admin buttons and outside services reported, for the console's activity page
 * (see App\Models\ActivityLog).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->string('source', 48);
            $table->string('level', 8)->default('info');
            $table->string('message', 1000);
            $table->json('data')->nullable();
            // Nullable, not NOT NULL: see the passengers migration (MariaDB's ON UPDATE CURRENT_TIMESTAMP)
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['source', 'created_at']);
            $table->index(['level', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
