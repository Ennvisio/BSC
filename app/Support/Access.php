<?php

namespace App\Support;

use App\Role;
use App\RoleDefinition;
use App\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Blade;

/**
 * What the signed-in user may open: the one place that turns a user's role
 * into permissions. Routes ask through the `permission` middleware, views
 * through @permitted.
 *
 * It answers "may this role open this", not "which vessel": ship users stay
 * pinned to their own vessel in the controllers, and who may act on a
 * requisition is still decided by the workflow from the built-in role codes.
 */
final class Access
{
    /** @param string ...$permissions any one of these is enough */
    public function allows(string ...$permissions): bool
    {
        return array_intersect($permissions, $this->permissionsOf(auth()->user())) !== [];
    }

    /** @return list<string> */
    public function permissionsOf(?User $user): array
    {
        $role = $user?->role;
        $code = $role->role ?? null;
        if (! $code) {
            return [];
        }
        if ($code === RoleDefinition::SUPER_ADMIN) {
            return PermissionCatalog::defaultsFor($code);
        }

        $definition = $this->definition($code);
        if ($definition !== null && ! $definition->is_active) {
            return [];
        }

        // No stored definition: this database does not have the table yet, or
        // a vessel server has not been sent the role. A built-in role then
        // keeps its default access, and any other role gets none.
        $department = $role->user_type === 'ship' ? 'ship' : ($definition->department ?? $role->user_type);

        return PermissionCatalog::normalise($code, (string) $department, $definition->permissions ?? PermissionCatalog::defaultsFor($code));
    }

    /** A role made on the Roles page. It has no part in the approval workflow. */
    public function isCustom(?User $user): bool
    {
        $code = $user?->role->role ?? null;

        return $code !== null && ! isset(Role::TYPE_BY_ROLE[$code]) && $this->definition($code) !== null;
    }

    public function roleName(?string $code): string
    {
        return $this->definitions()[$code]->name ?? ucwords(str_replace('-', ' ', (string) $code));
    }

    public function definition(string $code): ?RoleDefinition
    {
        return $this->definitions()[$code] ?? null;
    }

    /**
     * Read once per request, so a change on the Roles page applies from the
     * next page a user opens.
     *
     * @return array<string, RoleDefinition>
     */
    public function definitions(): array
    {
        $cache = request()->attributes;
        if (! $cache->has(self::class)) {
            $cache->set(self::class, $this->load());
        }

        return $cache->get(self::class);
    }

    /** @return array<string, RoleDefinition> */
    private function load(): array
    {
        try {
            return RoleDefinition::orderBy('id')->get()->keyBy('code')->all();
        } catch (QueryException $e) {
            // Only a missing table may fall back to the defaults. Any other
            // failure must not quietly give back access that was taken away.
            if ($e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table')) {
                return [];
            }
            throw $e;
        }
    }

    public static function registerBlade(): void
    {
        Blade::if('permitted', fn (string ...$permissions) => app(self::class)->allows(...$permissions));
    }
}
