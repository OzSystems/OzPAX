<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One line from a scheduled job, an admin button or an outside service, kept for the console's activity page as
 * well as the log file. Kept config('passengers.activity_log_days') days.
 *
 * data: whatever the source wants shown beside the message - for CalculateAirportTiers, the airports whose tier
 * changed ({icao, name, from, to, movements}).
 */
class ActivityLog extends Model
{
    use MassPrunable;

    public const LEVELS = ['info', 'warning', 'error'];

    public const UPDATED_AT = null;

    protected $table = 'activity_log';

    protected $guarded = [];

    protected $casts = [
        'data' => 'array',
        'created_at' => 'datetime',
    ];

    /** Writes the line to the log file, as "Source: message", and to the console's record. */
    public static function record(string $source, string $message, array $data = [], string $level = 'info'): void
    {
        Log::log($level, "{$source}: {$message}");

        // The console's record must never stop a job.
        try {
            static::create([
                'source' => $source,
                'level' => in_array($level, self::LEVELS, true) ? $level : 'info',
                'message' => mb_substr($message, 0, 1000),
                'data' => $data === [] ? null : $data,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(config('passengers.activity_log_days')));
    }
}
