<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // SQLite (the test database) has no CHANGE, but renames columns natively.
        if (DB::getDriverName() === 'sqlite') {
            $this->rename('departed_on_ground', 'connected_on_ground');

            return;
        }

        // MariaDB < 10.5.2 doesn't support the `RENAME COLUMN` shorthand, so
        // CHANGE is used instead (which requires restating the column type).
        DB::statement('ALTER TABLE flight_sessions CHANGE departed_on_ground connected_on_ground TINYINT(1) NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE flights CHANGE departed_on_ground connected_on_ground TINYINT(1) NOT NULL DEFAULT 0');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rename('connected_on_ground', 'departed_on_ground');

            return;
        }

        DB::statement('ALTER TABLE flight_sessions CHANGE connected_on_ground departed_on_ground TINYINT(1) NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE flights CHANGE connected_on_ground departed_on_ground TINYINT(1) NOT NULL DEFAULT 0');
    }

    private function rename(string $from, string $to): void
    {
        foreach (['flight_sessions', 'flights'] as $table) {
            // On a fresh database this runs before the migrations that add departed_on_ground (dated
            // later the same day), so there is nothing to rename yet: make the column it ends up as.
            Schema::table($table, fn (Blueprint $t) => Schema::hasColumn($table, $from)
                ? $t->renameColumn($from, $to)
                : $t->boolean($to)->default(false));
        }
    }
};
