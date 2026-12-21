<?php

namespace App\Console\Commands;

use App\Jobs\GenerateEventPassengers;
use App\Models\ActivityLog;
use App\Models\VatsimEvent;
use Illuminate\Console\Command;
use Throwable;

/**
 * Runs the event job now, here rather than on the queue, and says what it did or the error it hit: for checking
 * events on a server without waiting for the quarter hour.
 */
class GenerateEventPassengersNow extends Command
{
    protected $signature = 'events:generate';

    protected $description = 'Read the VATSIM events feed and build up event passengers now (what the scheduler runs every 15 minutes)';

    public function handle(): int
    {
        $feed = GenerateEventPassengers::fetch();
        $this->line($feed === null ? 'Could not read the VATSIM events feed.' : count($feed).' event(s) in the feed for '.config('passengers.events.division').'.');

        foreach ($feed ?? [] as $event) {
            $this->line("  {$event['id']}  {$event['name']}  {$event['start_time']} -> {$event['end_time']}");
        }

        try {
            dispatch_sync(new GenerateEventPassengers);
        } catch (Throwable $e) {
            $this->error(get_class($e).': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());

            return self::FAILURE;
        }

        $this->info((string) ActivityLog::where('source', 'GenerateEventPassengers')->latest('id')->value('message'));

        foreach (VatsimEvent::whereNull('cancelled_at')->where('end_at', '>', now()->subHours((int) config('passengers.events.cancel_hours_after')))->orderBy('start_at')->get() as $event) {
            $this->line(sprintf('  %s: %s, %d trip(s), %s made of %s',
                $event->name, $event->phase(), count($event->trips), number_format(array_sum($event->generated ?? [])), number_format(array_sum(array_column($event->trips, 'target')))));
        }

        return self::SUCCESS;
    }
}
