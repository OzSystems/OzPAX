<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Passenger;
use App\Models\PassengerName;
use App\Services\PassengerNamePool;
use App\Services\RandomUserNameProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;

/**
 * Fills the name pool from randomuser.me, then names any active passenger
 * without one. Only logs if the API is down, so generation never waits on it.
 */
class TopUpPassengerNamePool implements ShouldQueue
{
    use Queueable;

    public $timeout = 300;

    public $tries = 1;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('top-up-passenger-name-pool'))->dontRelease()->expireAfter(300)];
    }

    // Requests per run, at batch_size names each.
    private const MAX_REQUESTS_PER_RUN = 4;

    public function handle(RandomUserNameProvider $provider, PassengerNamePool $pool): void
    {
        $target = config('passengers.name_pool.target');
        $added = 0;
        $requests = 0;

        while ($requests < self::MAX_REQUESTS_PER_RUN) {
            $total = $pool->totalCount();

            if ($total >= $target) {
                break;
            }

            $requests++;
            $names = $provider->fetchNames(min(config('passengers.name_pool.batch_size'), $target - $total));

            if ($names === []) {
                ActivityLog::record('TopUpPassengerNamePool', 'fetchNames returned nothing (API unreachable?) - stopping this run.', [], 'warning');

                break;
            }

            $this->store($names);
            $added += count($names);
        }

        $named = $pool->nameTheNameless();

        ActivityLog::record('TopUpPassengerNamePool', sprintf(
            'Pool at %d/%d, added %d names, named %d nameless passengers, %d still nameless.',
            $pool->totalCount(),
            $target,
            $added,
            $named,
            Passenger::whereNull('name_id')->whereNotIn('status', Passenger::ENDED_STATUSES)->count()
        ));
    }

    /** @param  array<int, array{full_name: string, gender: ?string, nationality: ?string}>  $names */
    private function store(array $names): void
    {
        $now = Carbon::now();

        foreach (array_chunk($names, 500) as $chunk) {
            PassengerName::insert(array_map(fn (array $name) => [
                'full_name' => $name['full_name'],
                'gender' => $name['gender'],
                'nationality' => $name['nationality'],
                'source' => 'randomuser.me',
                'in_use' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }
    }
}
