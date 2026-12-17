<?php

namespace Database\Seeders;

use App\Role;
use App\RoleDefinition;
use App\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * One test account per role (built-in and custom), for checking menus and
 * permissions by hand on a local copy. Ship accounts sit on TEST_VESSEL_ID.
 *
 *   php artisan db:seed --class=RoleTestUsersSeeder
 *
 * Accounts: qa.<role code>@test.local, all with PASSWORD below.
 * Running it again resets their password and role; nothing else is touched.
 * It refuses to run anywhere but APP_ENV=local, and these accounts must never
 * reach a real server.
 */
class RoleTestUsersSeeder extends Seeder
{
    public const PASSWORD = 'Qa-lvieDev1ckVpSX5r';

    public const DOMAIN = 'test.local';

    public const TEST_VESSEL_ID = 5;

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->error('RoleTestUsersSeeder runs only with APP_ENV=local.');

            return;
        }

        foreach (RoleDefinition::orderBy('id')->get() as $definition) {
            $code = $definition->code;
            $type = Role::TYPE_BY_ROLE[$code] ?? ($definition->department === 'ship' ? 'ship' : $definition->department);

            $user = User::firstOrNew(['email' => "qa.{$code}@".self::DOMAIN]);
            $user->name = 'QA '.$definition->name;
            $user->password = Hash::make(self::PASSWORD);
            $user->status = true;
            $user->save();

            $role = Role::firstOrNew(['user_id' => $user->id]);
            $role->role = $code;
            $role->user_type = $type;
            $role->vessel_id = $type === 'ship' ? self::TEST_VESSEL_ID : null;
            $role->created_by = 'RoleTestUsersSeeder';
            $role->updated_by = 'RoleTestUsersSeeder';
            $role->status = true;
            $role->save();

            $this->command?->line("{$user->email}  ({$code}, {$type})");
        }
    }
}
