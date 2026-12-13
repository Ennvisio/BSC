<?php

namespace Tests\Feature\Sync\Modules;

use App\Role;
use App\RoleDefinition;
use App\Support\Access;
use App\Sync\Models\SyncConflict;
use App\Sync\RoleDelivery;
use App\Sync\SyncContext;
use App\Sync\WrongSideEdits;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Dynamic roles, step 3 (docs/role-permissions-proposal.md): roles are made
 * and changed in the office and take effect on board at the next sync.
 */
class RoleDefinitionSyncTest extends BusinessSyncTestCase
{
    private const OLD_RELEASE = '2026_12_01_000000_something_older';

    private function createRole(string $name, array $permissions): string
    {
        return $this->onCloud(function () use ($name, $permissions) {
            $this->as('admin@office.test')->post('/home/roles', ['name' => $name, 'department' => 'ship'])->assertRedirect()->assertSessionHasNoErrors();
            $role = RoleDefinition::where('name', $name)->firstOrFail();
            $this->save($role->code, $permissions, $name);

            return $role->code;
        });
    }

    /** Through the Roles page; use inside onCloud. */
    private function save(string $code, array $permissions, ?string $name = null): void
    {
        $role = RoleDefinition::where('code', $code)->firstOrFail();
        $this->as('admin@office.test')->post("/home/roles/{$role->id}/update", ['name' => $name ?? $role->name, 'permissions' => $permissions])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function createUser(string $email, string $role, int $vesselId = 7): TestResponse
    {
        return $this->onCloud(fn () => $this->as('admin@office.test')->postJson('/user/store', [
            'User_Name' => 'New Crew', 'email' => $email, 'password' => 'secret12', 'password_confirmation' => 'secret12',
            'User_Role' => $role, 'Vessel_Name' => $vesselId, 'user_type' => 'ship',
        ]));
    }

    /** What the server would let this user open. */
    private function may(string $server, string $email, string $permission): bool
    {
        return $this->on($server, function () use ($email, $permission) {
            request()->attributes->remove(Access::class);
            try {
                return in_array($permission, app(Access::class)->permissionsOf($this->user($email)), true);
            } finally {
                request()->attributes->remove(Access::class);
            }
        });
    }

    private function definition(string $server, string $code): ?object
    {
        return $this->on($server, fn () => DB::table('role_definitions')->where('code', $code)->first());
    }

    private function assertSameRolesOnBoard(): void
    {
        $all = fn () => DB::table('role_definitions')->orderBy('code')->get(['code', 'name', 'department', 'is_builtin', 'is_active', 'permissions'])->map(fn ($r) => (array) $r)->all();
        $this->assertSame($this->onCloud($all), $this->onShip($all));
        $this->assertSame(0, $this->onShip(fn () => SyncConflict::query()->count()));
    }

    /** The ship as its own installation leaves it: built-in roles under its own local ids. */
    private function shipInstalledItsOwnRoles(bool $sameIds = true): void
    {
        $uuids = $this->onCloud(fn () => DB::table('role_definitions')->pluck('sync_uuid', 'code')->all());
        $this->onShip(fn () => SyncContext::withoutCapture(function () use ($uuids, $sameIds) {
            DB::table('role_definitions')->delete();
            RoleDefinition::installBuiltIns();
            foreach ($uuids as $code => $uuid) {
                DB::table('role_definitions')->where('code', $code)->update(['sync_uuid' => $sameIds ? $uuid : $this->newUuid()]);
            }
        }));
    }

    public function test_every_server_gives_a_built_in_role_the_same_id(): void
    {
        $migration = require database_path('migrations/2026_12_13_110000_add_sync_columns_to_role_definitions_table.php');
        $ids = $this->onCloud(fn () => DB::table('role_definitions')->orderBy('code')->pluck('sync_uuid', 'code')->all());
        $this->assertCount(17, array_unique($ids));

        $again = $this->onShip(function () use ($migration) {
            $migration->down();
            $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('role_definitions', 'sync_uuid'));
            $migration->up();
            $migration->up(); // a repeat is harmless

            return DB::table('role_definitions')->orderBy('code')->pluck('sync_uuid', 'code')->all();
        });
        $this->assertSame($ids, $again);
        $this->assertSame('224dc9c9-5ac9-51e8-9f20-aca2a5372705', $ids['master'], 'must never change: servers already in use depend on it');
    }

    public function test_a_changed_built_in_role_applies_on_board_after_the_next_sync(): void
    {
        $this->assertCycleOk();
        $this->assertTrue($this->may('ship', 'ce@mvtest.test', 'stock.view'));
        $this->onCloud(fn () => $this->save('chief-engineer', array_values(array_diff(json_decode($this->definition('cloud', 'chief-engineer')->permissions, true), ['stock.view', 'stock.report']))));

        $this->assertTrue($this->may('ship', 'ce@mvtest.test', 'stock.view'), 'the old access until the ship syncs');
        $this->assertCycleOk();

        $this->assertFalse($this->may('ship', 'ce@mvtest.test', 'stock.view'));
        $this->assertTrue($this->may('ship', 'master@mvtest.test', 'stock.view'), 'other roles are untouched');
        $this->assertSameRolesOnBoard();
    }

    public function test_a_new_role_and_its_user_reach_the_ship_in_the_right_order(): void
    {
        $this->assertCycleOk(); // the ship is known to run this release
        $code = $this->createRole('Third Officer', ['certificates.view']);
        $this->createUser('3o@mvtest.test', $code)->assertOk();

        $sent = $this->onCloud(fn () => DB::table('sync_outbox')->orderBy('id')->get());
        $role = $sent->search(fn ($e) => $e->table_name === 'role_definitions' && $e->row_uuid === $this->definition('cloud', $code)->sync_uuid);
        $user = $sent->search(fn ($e) => $e->table_name === 'roles');
        $this->assertLessThan($user, $role);
        $this->assertCycleOk();

        $this->assertTrue($this->may('ship', '3o@mvtest.test', 'certificates.view'));
        $this->assertFalse($this->may('ship', '3o@mvtest.test', 'stock.view'));
        $this->assertSameRolesOnBoard();
    }

    public function test_a_new_role_raises_on_board_and_the_requisition_reaches_the_office(): void
    {
        $this->assertCycleOk();
        $code = $this->createRole('Third Engineer', ['requisitions.view']);
        $this->onCloud(function () use ($code) {
            $role = RoleDefinition::where('code', $code)->firstOrFail();
            $this->as('admin@office.test')->post("/home/roles/{$role->id}/update", ['name' => $role->name, 'permissions' => ['requisitions.raise'], 'raise_side' => 'raise.engine'])->assertSessionHasNoErrors();
        });
        $this->createUser('3e@mvtest.test', $code)->assertOk();
        $this->assertCycleOk();

        $orderId = $this->draftOnBoard(['ME-100' => 2]);
        $uuid = $this->onShip(function () use ($orderId, $code) {
            DB::table('orders')->where('id', $orderId)->update(['created_by' => $this->userId('3e@mvtest.test'), 'created_by_role' => $code]);
            $this->as('3e@mvtest.test')->post("/requisition/{$orderId}/submit")->assertRedirect('/pending/requisition');
            $this->approve('ce@mvtest.test', $orderId)->assertOk();

            return $this->uuidFor('orders', $orderId);
        });
        $this->assertCycleOk();

        $this->onCloud(function () use ($uuid, $code) {
            $order = \App\Order::findOrFail($this->idOf('orders', $uuid));
            $this->assertSame($code, $order->created_by_role);
            $this->assertSame($this->userId('3e@mvtest.test'), (int) $order->orderApproval->second_eng_app);
            $this->assertSame($this->userId('ce@mvtest.test'), (int) $order->orderApproval->chief_eng_app);
            $this->assertSame('Third Engineer', $order->receiptConfirmerLabel());
        });
    }

    public function test_the_ship_matches_the_built_in_roles_it_installed_itself(): void
    {
        foreach ([true, false] as $sameIds) {
            $this->shipInstalledItsOwnRoles($sameIds);
            $this->onCloud(fn () => $this->save('master', $sameIds ? ['requisitions.view'] : ['requisitions.view', 'certificates.view']));
            $this->assertCycleOk();

            $this->assertSame(17, $this->onShip(fn () => DB::table('role_definitions')->count()), 'matched, not added twice');
            $this->assertSame($this->definition('cloud', 'master')->permissions, $this->definition('ship', 'master')->permissions);
            $this->assertSame(0, $this->onShip(fn () => SyncConflict::query()->where('status', SyncConflict::STATUS_NEEDS_REVIEW)->count()));
        }
    }

    public function test_a_role_switched_off_in_the_office_is_off_on_board(): void
    {
        $this->assertCycleOk();
        $code = $this->createRole('Cadet', ['certificates.view']);
        $this->assertCycleOk();
        $this->onCloud(fn () => $this->as('admin@office.test')->post('/home/roles/'.$this->definition('cloud', $code)->id.'/toggle')->assertSessionHasNoErrors());
        $this->assertCycleOk();

        $this->assertSame(0, (int) $this->definition('ship', $code)->is_active);
    }

    public function test_names_passed_between_roles_arrive(): void
    {
        $this->assertCycleOk();
        $cook = $this->createRole('Cook', ['certificates.view']);
        $steward = $this->createRole('Steward', ['surveys.view']);
        $this->assertCycleOk();

        $this->onCloud(function () use ($cook, $steward) {
            $this->save($cook, ['stock.view'], 'Spare');
            $this->save($steward, ['surveys.view'], 'Cook');
            $this->save($cook, ['stock.view'], 'Steward');
        });
        $this->assertCycleOk();

        $this->assertSame(['Steward', 'Cook'], [$this->definition('ship', $cook)->name, $this->definition('ship', $steward)->name]);
        $this->assertSameRolesOnBoard();
    }

    public function test_the_ship_cannot_change_a_role_and_never_sends_one(): void
    {
        $this->onShip(function () {
            $master = RoleDefinition::where('code', 'master')->firstOrFail();
            try {
                $master->update(['permissions' => ['vessels.view']]);
                $this->fail('a role was changed on board');
            } catch (\App\Sync\Exceptions\WrongSideEdit) {
            }
            WrongSideEdits::outsideTheApplication(fn () => DB::table('role_definitions')->where('code', 'master')->update(['permissions' => '["users.view"]']));
        });
        $before = $this->definition('cloud', 'master')->permissions;
        $this->assertCycleOk();

        $this->assertSame($before, $this->definition('cloud', 'master')->permissions);
    }

    public function test_a_ship_on_an_older_release_gets_every_role_once_it_is_updated(): void
    {
        // The older release: it has passed the changes by, and said so.
        $code = $this->createRole('Third Officer', ['certificates.view']);
        $this->onCloud(function () {
            DB::table('sync_outbox')->delete();
            DB::table('sync_nodes')->where('vessel_id', 7)->update(['schema_version' => self::OLD_RELEASE]);
        });
        $this->createUser('3o@mvtest.test', $code)->assertStatus(422)->assertJsonValidationErrors('User_Role');
        $this->createUser('co2@mvtest.test', 'chief-officer')->assertOk();
        $this->createUser('3o@mvother.test', $code, 8)->assertOk(); // no server of its own
        $this->assertNull($this->definition('ship', $code));

        $this->assertCycleOk();
        $this->assertSameRolesOnBoard();
        $this->assertSame([7], $this->onCloud(fn () => DB::table('sync_outbox')->where('table_name', 'role_definitions')->distinct()->pluck('vessel_id')->map(fn ($v) => (int) $v)->all()), 'queued for this ship only');

        $queued = $this->onCloud(fn () => DB::table('sync_outbox')->where('table_name', 'role_definitions')->count());
        $this->assertCycleOk();
        $this->assertSame($queued, $this->onCloud(fn () => DB::table('sync_outbox')->where('table_name', 'role_definitions')->count()), 'once, not at every cycle');

        $this->createUser('3o@mvtest.test', $code)->assertOk();
        $this->assertCycleOk();
        $this->assertTrue($this->may('ship', '3o@mvtest.test', 'certificates.view'));
    }

    public function test_crew_who_already_have_a_new_role_can_still_be_corrected_while_the_ship_is_behind(): void
    {
        $this->assertCycleOk();
        $code = $this->createRole('Third Officer', ['certificates.view']);
        $this->createUser('3o@mvtest.test', $code)->assertOk();
        $this->onCloud(function () use ($code) {
            DB::table('sync_nodes')->where('vessel_id', 7)->update(['schema_version' => self::OLD_RELEASE]);
            $form = ['user_id' => $this->userId('3o@mvtest.test'), 'User_Name' => 'Corrected', 'email' => '3o@mvtest.test', 'User_Role' => $code, 'Vessel_Name' => 7, 'user_type' => 'ship'];
            $_POST['user_id'] = $this->userId('3o@mvtest.test'); // the form's own validation reads it there
            try {
                $this->as('admin@office.test')->postJson('/user/update', $form)->assertOk();
            } finally {
                unset($_POST['user_id']);
            }
            $this->assertSame('Corrected', $this->user('3o@mvtest.test')->name);
        });
    }

    public function test_the_release_marker_is_a_real_migration(): void
    {
        $this->assertFileExists(database_path('migrations/'.RoleDelivery::SINCE.'.php'));
        $this->assertTrue($this->onCloud(fn () => DB::table('migrations')->where('migration', RoleDelivery::SINCE)->exists()));
    }
}
