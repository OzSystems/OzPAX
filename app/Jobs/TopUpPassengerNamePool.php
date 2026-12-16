<?php

namespace App\Jobs;

use App\Models\Passenger;
use App\Models\PassengerName;
use App\Services\PassengerNamePool;
use App\Services\RandomUserNameProvider;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Fills the shared name pool (see PassengerNamePool) up to
 * config('passengers.name_pool.target') names, then names any passenger
 * still under way without one. Runs hourly (see routes/console.php), before
 * generation; once the pool is full it only does the naming. Fails soft - if
 * randomuser.me is unreachable, this just logs, since generation must never
 * block waiting on the name API.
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

    // randomuser.me requests per run, at up to batch_size names each - fills an empty pool within a few hours
    // without leaning on the free API.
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
                Log::warning('TopUpPassengerNamePool: fetchNames returned nothing (API unreachable?) - stopping this run.');

                break;
            }

            $this->store($names);
            $added += count($names);
        }

        $named = $pool->nameTheNameless();

        Log::info(sprintf(
            'TopUpPassengerNamePool: pool at %d/%d, added %d names, named %d nameless passengers, %d still nameless.',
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
