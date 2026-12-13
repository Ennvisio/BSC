<?php

namespace App\Http\Controllers;

use App\Role;
use App\RoleDefinition;
use App\Support\PermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The Roles page: create a role, choose what it may open, switch it off.
 * Super admin only, by the routes' `role:super-admin` middleware.
 *
 * What is saved here is read by App\Support\Access on every request, and is
 * sent to vessel servers at their next sync (config/sync.php). Vessels only
 * receive roles: this page is the office's.
 */
class RoleDefinitionController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        return view('layouts.role-definitions', [
            'roles' => RoleDefinition::orderByDesc('is_builtin')->orderBy('id')->get(),
            'userCounts' => Role::where('status', true)->groupBy('role')->selectRaw('role, count(*) as total')->pluck('total', 'role'),
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', $this->uniqueName()],
            'department' => ['required', Rule::in(array_keys(RoleDefinition::DEPARTMENTS))],
            'copy_from' => ['nullable', 'integer', 'exists:role_definitions,id'],
        ]);

        $copied = empty($data['copy_from']) ? [] : RoleDefinition::findOrFail($data['copy_from'])->permissions;

        $role = DB::transaction(function () use ($data, $copied) {
            $code = $this->newCode($data['name']);
            $role = RoleDefinition::create([
                'code' => $code,
                'name' => $data['name'],
                'department' => $data['department'],
                'is_builtin' => false,
                'is_active' => true,
                'permissions' => PermissionCatalog::normalise($code, $data['department'], $copied),
            ]);
            $this->record($role, 'created', ['added' => $role->permissions]);

            return $role;
        });

        return redirect()->route('role-definitions.edit', $role)->with('message', 'Role created. Now choose what it may open.');
    }

    public function edit(RoleDefinition $role)
    {
        return view('layouts.role-definition-edit', [
            'role' => $role,
            'modules' => PermissionCatalog::modulesFor($role->department, ! $role->is_builtin),
            'kept' => PermissionCatalog::lockedFor($role->code),
            'userCount' => $role->userCount(),
            'history' => $role->history()->limit(20)->get(),
        ]);
    }

    public function update(Request $request, RoleDefinition $role)
    {
        $this->refuseLocked($role);

        $request->merge(['name' => $role->is_builtin ? $role->name : trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', $this->uniqueName($role)],
            'permissions' => ['array'],
            'permissions.*' => [Rule::in(array_diff(PermissionCatalog::keysFor($role->department, ! $role->is_builtin), array_keys(PermissionCatalog::RAISE_SIDES)))],
            'raise_side' => ['nullable', Rule::in(array_keys(PermissionCatalog::RAISE_SIDES))],
        ], ['permissions.*.in' => 'One of the chosen permissions cannot be given to this role.']);

        $permissions = $data['permissions'] ?? [];
        if (array_intersect(PermissionCatalog::RAISE, $permissions) !== []) {
            if (empty($data['raise_side'])) {
                throw ValidationException::withMessages(['raise_side' => 'Choose Deck or Engine: it decides who approves this role\'s requisitions first.'])
                    ->redirectTo(route('role-definitions.edit', $role));
            }
            $permissions[] = $data['raise_side'];
        }

        $changed = $this->apply($role, 'updated', $data['name'], $permissions);

        return redirect()->route('role-definitions.edit', $role)->with('message', $changed ? 'Role saved.' : 'Nothing was changed.');
    }

    /** Puts a built-in role back to the access it started with. */
    public function reset(RoleDefinition $role)
    {
        $this->refuseLocked($role);
        abort_unless($role->is_builtin, 422, 'Only a built-in role has a default to go back to.');

        $changed = $this->apply($role, 'reset', $role->name, PermissionCatalog::defaultsFor($role->code));

        return redirect()->route('role-definitions.edit', $role)
            ->with('message', $changed ? 'Role reset to its default access.' : 'This role already has its default access.');
    }

    /** Switches a custom role on or off. Roles are never deleted, so history keeps its meaning. */
    public function toggle(RoleDefinition $role)
    {
        abort_if($role->is_builtin, 422, 'A built-in role cannot be switched off.');

        if ($role->is_active && ($count = $role->userCount()) > 0) {
            throw ValidationException::withMessages([
                'role' => "This role cannot be switched off while {$count} user(s) have it. Give them another role first.",
            ]);
        }

        DB::transaction(function () use ($role) {
            $role->update(['is_active' => ! $role->is_active]);
            $this->record($role, $role->is_active ? 'activated' : 'deactivated');
        });

        return redirect()->route('role-definitions.edit', $role)->with('message', $role->is_active ? 'Role switched on.' : 'Role switched off.');
    }

    /** @param  list<string>  $permissions */
    private function apply(RoleDefinition $role, string $action, string $name, array $permissions): bool
    {
        return DB::transaction(function () use ($role, $action, $name, $permissions) {
            $before = RoleDefinition::whereKey($role->id)->lockForUpdate()->firstOrFail();
            $after = PermissionCatalog::normalise($role->code, $role->department, $permissions);

            $changes = array_filter([
                'name' => $before->name === $name ? null : [$before->name, $name],
                'added' => array_values(array_diff($after, $before->permissions)),
                'removed' => array_values(array_diff($before->permissions, $after)),
            ]);
            if ($changes === []) {
                return false;
            }

            $before->update(['name' => $name, 'permissions' => $after]);
            $this->record($role, $action, $changes);

            return true;
        });
    }

    private function refuseLocked(RoleDefinition $role): void
    {
        abort_if($role->isLocked(), 403, 'The Super Admin role always has full access and cannot be changed.');
    }

    /** Names are compared without regard to case on every database. */
    private function uniqueName(?RoleDefinition $except = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($except) {
            $taken = RoleDefinition::whereRaw('LOWER(name) = ?', [mb_strtolower((string) $value)])
                ->when($except, fn ($q) => $q->whereKeyNot($except->id))
                ->exists();
            if ($taken) {
                $fail('Another role already has this name.');
            }
        };
    }

    /**
     * The "custom-" prefix keeps a new role from ever matching a role name the
     * code gives special access to, such as "admin".
     */
    private function newCode(string $name): string
    {
        $base = 'custom-'.(Str::limit(Str::slug($name), 60, '') ?: 'role');
        $code = $base;
        for ($n = 2; RoleDefinition::where('code', $code)->exists(); $n++) {
            $code = $base.'-'.$n;
        }

        return $code;
    }

    private function record(RoleDefinition $role, string $action, array $changes = []): void
    {
        $role->history()->create([
            'user_id' => auth()->id(),
            'user_name' => auth()->user()->name,
            'action' => $action,
            'changes' => $changes ?: null,
        ]);
    }
}
