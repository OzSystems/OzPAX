<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\BoardingDecision;
use App\Models\Passenger;
use App\Models\PassengerEvent;
use App\Models\PassengerFlightHistory;
use App\Services\HomeStats;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A hard reset of passenger data after a change to the core rules: every passenger generated before the date, with
 * their flights, events and names on the console, and every boarding decision from before it. Flights are kept.
 */
class ResetPassengers extends Command
{
    protected $signature = 'passengers:reset {before : Delete passengers generated before this date (UTC), e.g. 2026-12-14} {--force : Skip the confirmation}';

    protected $description = 'Delete every passenger generated before a date, with their flights and events, and older boarding decisions';

    public function handle(): int
    {
        try {
            $before = Carbon::parse($this->argument('before'), 'UTC')->startOfDay();
        } catch (Throwable) {
            $this->error('Not a date: '.$this->argument('before'));

            return self::FAILURE;
        }

        $passengers = Passenger::where('generated_at', '<', $before);
        $counts = [
            'passengers' => (clone $passengers)->count(),
            'of them on board now' => (clone $passengers)->where('status', 'boarded')->count(),
            'flights flown by them' => PassengerFlightHistory::whereIn('passenger_id', (clone $passengers)->select('id'))->count(),
            'passenger events' => PassengerEvent::whereIn('passenger_id', (clone $passengers)->select('id'))->count(),
            'boarding decisions' => BoardingDecision::where('decided_at', '<', $before)->count(),
        ];

        $this->info("Before {$before->toDateTimeString()} UTC:");
        $this->table(['', 'Rows'], collect($counts)->map(fn ($n, $what) => [$what, number_format($n)])->values()->all());

        if (array_sum($counts) === 0) {
            $this->info('Nothing to delete.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete all of this? It cannot be undone.')) {
            $this->line('Nothing deleted.');

            return self::SUCCESS;
        }

        $deleted = 0;

        Passenger::where('generated_at', '<', $before)->select('id')->chunkById(1000, function ($chunk) use (&$deleted) {
            $ids = $chunk->pluck('id')->all();

            DB::transaction(function () use ($ids, &$deleted) {
                PassengerFlightHistory::whereIn('passenger_id', $ids)->delete();
                PassengerEvent::whereIn('passenger_id', $ids)->delete();
                $deleted += Passenger::whereIn('id', $ids)->delete();
            });
        });

        $decisions = 0;

        do {
            $removed = BoardingDecision::where('decided_at', '<', $before)->limit(1000)->delete();
            $decisions += $removed;
        } while ($removed > 0);

        Cache::forget(HomeStats::CACHE_KEY);

        $this->info('Deleted '.number_format($deleted).' passengers and '.number_format($decisions).' boarding decisions.');
        ActivityLog::record('PassengersReset', 'Deleted '.number_format($deleted).' passengers generated before '.$before->toDateString().' and '.number_format($decisions).' boarding decisions.', ['before' => $before->toDateString(), 'passengers' => $deleted, 'decisions' => $decisions], 'warning');

        return self::SUCCESS;
    }
}
