<?php

namespace App\Services;

use App\Models\Passenger;
use App\Models\PassengerName;
use Illuminate\Database\Eloquent\Collection;

/**
 * A shared pool of realistic names (config('passengers.name_pool.target'), filled from randomuser.me by
 * TopUpPassengerNamePool) that every passenger draws from at random. Names are reused freely: with a pool this size
 * two travellers rarely share one, and when they do it is no stranger than two John Smiths on one flight. Names
 * used to be held by one passenger at a time and handed back when their trip ended, which left every passenger
 * generated while they were all taken without a name.
 *
 * passenger_names.in_use is left over from that and no longer read.
 */
class PassengerNamePool
{
    /** @var array{0: int, 1: int}|null lowest and highest name id */
    private ?array $idRange = null;

    /**
     * $count names picked at random, with repeats possible. Empty only while the pool is.
     *
     * @return Collection<int, PassengerName>
     */
    public function pick(int $count): Collection
    {
        if ($count <= 0) {
            return new Collection;
        }

        $this->idRange ??= [(int) PassengerName::min('id'), (int) PassengerName::max('id')];
        [$min, $max] = $this->idRange;

        if ($max === 0) {
            $this->idRange = null;

            return new Collection;
        }

        // Ids are never deleted, so nearly every random id in the range is a name. One that isn't is drawn again.
        $picked = new Collection;

        for ($attempt = 0; $attempt < 3 && $picked->count() < $count; $attempt++) {
            $ids = [];

            for ($i = $picked->count(); $i < $count; $i++) {
                $ids[] = random_int($min, $max);
            }

            $names = PassengerName::whereIn('id', array_unique($ids))->get()->keyBy('id');

            foreach ($ids as $id) {
                if (isset($names[$id])) {
                    $picked->push($names[$id]);
                }
            }
        }

        return $picked;
    }

    /**
     * Gives a name to every passenger still under way who has none - generated while the pool was empty, or before
     * names were reused. They show as "Passenger #id" until then.
     *
     * @return int Passengers named.
     */
    public function nameTheNameless(): int
    {
        $named = 0;

        while (true) {
            $ids = Passenger::whereNull('name_id')
                ->whereNotIn('status', Passenger::ENDED_STATUSES)
                ->orderBy('id')
                ->limit(1000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                return $named;
            }

            $names = $this->pick($ids->count());

            if ($names->isEmpty()) {
                return $named;
            }

            foreach ($names->values() as $i => $name) {
                Passenger::where('id', $ids[$i])->whereNull('name_id')->update(['name_id' => $name->id]);
            }

            $named += $names->count();
        }
    }

    public function totalCount(): int
    {
        return PassengerName::count();
    }
}
