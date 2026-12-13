<?php

namespace App;

use App\Support\PermissionCatalog;
use Illuminate\Database\Eloquent\Model;

/**
 * A role and what it may open. `code` is the value kept in roles.role, so
 * App\Role remains "which role this user has" and this is "what that role is".
 */
class RoleDefinition extends Model
{
    public const DEPARTMENTS = ['srd' => 'Office: SRD', 'ssm' => 'Office: SSM', 'ship' => 'Ship'];

    public const SUPER_ADMIN = 'super-admin';

    private const BUILT_IN_NAMES = [
        'super-admin' => 'Super Admin',
        'gm-srd' => 'GM (SRD)', 'dgm-srd' => 'DGM (SRD)', 'agm-srd' => 'AGM (SRD)', 'am-srd' => 'AM (SRD)',
        'superintendent-srd' => 'Superintendent (SRD)',
        'technical-superintendent' => 'Technical Superintendent', 'marine-superintendent' => 'Marine Superintendent',
        'dgm-ssm' => 'DGM (SSM)', 'agm-ssm' => 'AGM (SSM)', 'am-ssm' => 'AM (SSM)', 'superintendent-ssm' => 'Superintendent (SSM)',
        'master' => 'Master', 'chief-engineer' => 'Chief Engineer', 'chief-officer' => 'Chief Officer',
        'second-engineer' => 'Second Engineer', 'operator' => 'Operator',
    ];

    protected $fillable = ['code', 'name', 'department', 'is_builtin', 'is_active', 'permissions'];

    protected $casts = ['is_builtin' => 'boolean', 'is_active' => 'boolean', 'permissions' => 'array'];

    /** @return array<string, self> the built-in roles as first installed, not saved */
    public static function builtIns(): array
    {
        $roles = [];
        foreach (self::BUILT_IN_NAMES as $code => $name) {
            $roles[$code] = new self([
                'code' => $code,
                'name' => $name,
                'department' => Role::TYPE_BY_ROLE[$code],
                'is_builtin' => true,
                'is_active' => true,
                'permissions' => PermissionCatalog::defaultsFor($code),
            ]);
        }

        return $roles;
    }

    /** Adds any built-in role that is missing. An existing one is left as it is. */
    public static function installBuiltIns(): void
    {
        foreach (self::builtIns() as $code => $role) {
            if (! self::where('code', $code)->exists()) {
                $role->save();
            }
        }
    }

    public function history()
    {
        return $this->hasMany(RoleDefinitionChange::class)->latest('id');
    }

    /** The super admin must never be able to lock everyone out. */
    public function isLocked(): bool
    {
        return $this->code === self::SUPER_ADMIN;
    }

    public function departmentLabel(): string
    {
        return self::DEPARTMENTS[$this->department] ?? 'Administrator';
    }

    /** Accounts in use that have this role. */
    public function userCount(): int
    {
        return Role::where('role', $this->code)->where('status', true)->count();
    }
}
