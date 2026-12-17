<?php

namespace App\Services;

use App\Models\Passenger;
use App\Models\PassengerName;
use Illuminate\Database\Eloquent\Collection;

/**
 * The shared name pool every passenger draws from at random, with repeats.
 * passenger_names.in_use is no longer read.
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
     * Names every active passenger who has none (shown as "Passenger #id").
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
