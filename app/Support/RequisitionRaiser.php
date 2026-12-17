<?php

namespace App\Support;

use App\Order;
use App\Role;
use App\User;

/**
 * Who may raise requisitions, and which side of the ship they raise for.
 *
 * Chief Officer (deck) and Second Engineer (engine room) always may. A ship
 * role made on the Roles page may when it is given the permission, and then
 * raises for the side chosen there: its requisitions go to the Master like
 * the Chief Officer's, or to the Chief Engineer like the Second Engineer's.
 * The requisition keeps the role's own code in created_by_role.
 *
 * $kind is ITEM or SERVICE: each has its own permission.
 */
final class RequisitionRaiser
{
    public const ITEM = 'requisitions';

    public const SERVICE = 'service_requisitions';

    /** The approval column the raiser signs in, which decides who reviews it next. */
    public const COLUMNS = ['chief-officer' => 'cheif_ofcr_app', 'second-engineer' => 'second_eng_app'];

    public function __construct(private Access $access)
    {
    }

    /** Whose place this user takes when raising: chief-officer, second-engineer, or null when they may not raise. */
    public function sideOfUser(?User $user, string $kind): ?string
    {
        $role = $user?->role;
        if ($role === null) {
            return null;
        }
        if (in_array($role->role, Order::RAISER_ROLES, true)) {
            return $role->role;
        }
        if (! $this->access->isCustom($user) || $role->user_type !== 'ship' || empty($role->vessel_id)) {
            return null;
        }

        return $this->side($this->access->permissionsOf($user), $kind);
    }

    /**
     * Limits a requisition list to what the user's own role raised, when that
     * is a new role that raises this kind - as the Chief Officer's and Second
     * Engineer's item lists are. A new role that only views still sees its
     * whole vessel, or it would see nothing.
     */
    public function ownOnly(mixed $query, ?User $user, string $kind): mixed
    {
        return $this->access->isCustom($user) && $this->sideOfUser($user, $kind) !== null
            ? $query->where('created_by_role', $user->role->role)
            : $query;
    }

    /** The same for a role code, such as the one kept on a requisition. */
    public function sideOfRole(?string $code, string $kind): ?string
    {
        if (in_array($code, Order::RAISER_ROLES, true)) {
            return $code;
        }
        $definition = $this->customShipRole($code);

        return $definition === null || ! $definition->is_active ? null : $this->side($definition->permissions, $kind);
    }

    /**
     * The role that confirms receipt of what $code raised: that role itself.
     * The Master does when there is no such raiser, and also when a new role
     * may no longer raise or has nobody left on the vessel, so a delivery is
     * never left with no one to confirm it.
     */
    public function receiptRole(?string $code, ?int $vesselId, string $kind): string
    {
        if (in_array($code, Order::RAISER_ROLES, true)) {
            return $code;
        }

        return $this->sideOfRole($code, $kind) !== null
            && Role::where('role', $code)->where('vessel_id', $vesselId)->where('status', true)->exists()
                ? $code : 'master';
    }

    /** A role's name for people. Built-in roles keep the wording each page has always used. */
    public function label(?string $code): string
    {
        return $this->customRole($code)->name ?? ucwords(str_replace('-', ' ', (string) $code));
    }

    /** @return list<string> every ship role, the new ones included */
    public function shipRoles(): array
    {
        $custom = array_filter($this->access->definitions(), fn ($d) => $d->department === 'ship');

        return array_values(array_unique([...array_keys(array_filter(Role::TYPE_BY_ROLE, fn ($type) => $type === 'ship')), ...array_keys($custom)]));
    }

    /** @param  list<string>  $permissions */
    private function side(array $permissions, string $kind): ?string
    {
        $sides = array_values(array_intersect_key(PermissionCatalog::RAISE_SIDES, array_flip($permissions)));

        return in_array($kind.'.raise', $permissions, true) && count($sides) === 1 ? $sides[0] : null;
    }

    private function customRole(?string $code): ?\App\RoleDefinition
    {
        return $code === null || isset(Role::TYPE_BY_ROLE[$code]) ? null : $this->access->definition($code);
    }

    private function customShipRole(?string $code): ?\App\RoleDefinition
    {
        $definition = $this->customRole($code);

        return $definition?->department === 'ship' ? $definition : null;
    }
}
