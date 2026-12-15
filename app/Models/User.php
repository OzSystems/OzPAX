<?php

namespace App\Models;

use App\Services\OzSystems\Members;
use Illuminate\Foundation\Auth\User as Authenticatable;
use LogicException;

/**
 * Someone with an OzSystems account, as OzSystems describes them. Read only, and not in the database: see
 * App\Services\OzSystems\Members. The same as OzBays' User, less what OzPAX has no use for.
 */
class User extends Authenticatable
{
    /** The id is the VATSIM CID. */
    public $incrementing = false;

    /** @param array<string, mixed> $account */
    public static function fromAccount(array $account): self
    {
        $user = new self;
        $user->exists = true;
        $user->setRawAttributes([
            'id' => (int) $account['cid'],
            'active' => (bool) $account['active'],
            'names' => $account['name'],
            'role_list' => $account['roles'] ?? [],
            'ability_list' => $account['attributes'] ?? [],
            'sessions_valid_from' => $account['sessions_valid_from'] ?? null,
        ], true);

        return $user;
    }

    public static function find($cid): ?self
    {
        return is_numeric($cid) ? app(Members::class)->find((int) $cid) : null;
    }

    public function fresh($with = []): ?self
    {
        return self::find($this->id);
    }

    /** Their name as they chose to show it: 'FLC' with their CID, 'FL' without, 'F' first name only. */
    public function fullName($format): ?string
    {
        return $this->names[['FLC' => 'full', 'FL' => 'short', 'F' => 'first'][$format] ?? ''] ?? null;
    }

    /** @return array<int, string> most senior first */
    public function roleNames(): array
    {
        return $this->role_list;
    }

    /** @param array<int, string> $roles */
    public function hasAnyRole(array $roles): bool
    {
        return array_intersect($roles, $this->role_list) !== [];
    }

    /**
     * Holds this OzPAX attribute in OzSystems. Only trusted while OzSystems can be read, and never for a suspended
     * account. Used by the gate - call can() instead.
     */
    public function holds(string $attribute): bool
    {
        return $this->active && in_array($attribute, $this->ability_list, true) && ! app(Members::class)->isStale();
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('Accounts are changed in OzSystems, not OzPAX.');
    }

    protected function newBaseQueryBuilder()
    {
        throw new LogicException('Accounts are not in the OzPAX database. Use App\Services\OzSystems\Members.');
    }
}
