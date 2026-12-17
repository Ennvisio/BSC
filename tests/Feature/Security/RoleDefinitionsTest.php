<?php

namespace Tests\Feature\Security;

use App\Role;
use App\RoleDefinition;
use App\RoleDefinitionChange;
use App\Support\PermissionCatalog;
use App\User;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/** The Roles page and its tables (docs/role-permissions-proposal.md, step 1). */
class RoleDefinitionsTest extends TestCase
{
    use BuildsRequisitionSchema;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['navisuite.mode' => 'cloud', 'navisuite.vessel_id' => null]);
        $this->buildRequisitionSchema();
        Artisan::call('migrate', ['--path' => [database_path('migrations/2026_12_13_100000_create_role_definitions_tables.php')], '--realpath' => true, '--force' => true]);
        $this->admin = $this->makeUser('super-admin');
        $this->actingAs($this->admin);
    }

    private function role(string $code): RoleDefinition
    {
        return RoleDefinition::where('code', $code)->firstOrFail();
    }

    private function createRole(array $data = []): RoleDefinition
    {
        $this->post('/home/roles', $data + ['name' => 'Store Manager', 'department' => 'ssm'])->assertSessionHasNoErrors()->assertRedirect();

        return RoleDefinition::latest('id')->firstOrFail();
    }

    public function test_every_built_in_role_is_installed_once_and_matches_the_departments_in_use(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(Role::TYPE_BY_ROLE), RoleDefinition::pluck('code')->all());
        foreach (Role::TYPE_BY_ROLE as $code => $department) {
            $this->assertSame($department, $this->role($code)->department, $code);
            $this->assertTrue($this->role($code)->is_builtin);
        }

        $this->role('am-ssm')->update(['permissions' => ['requisitions.view']]);
        RoleDefinition::installBuiltIns();
        $this->assertSame(17, RoleDefinition::count());
        $this->assertSame(['requisitions.view'], $this->role('am-ssm')->permissions, 'an edited role is not overwritten');
    }

    public function test_defaults_are_the_access_roles_have_today(): void
    {
        $this->assertContains('stock.update', $this->role('master')->permissions);
        $this->assertNotContains('consumption.log', $this->role('master')->permissions);
        $this->assertNotContains('certificates.view', $this->role('chief-officer')->permissions);
        $this->assertNotContains('pms.view', $this->role('am-ssm')->permissions);
        $this->assertNotContains('stock.view', $this->role('marine-superintendent')->permissions);
        $this->assertContains('vessels.edit', $this->role('gm-srd')->permissions);
        $this->assertNotContains('vessels.delete', $this->role('gm-srd')->permissions);

        // A default is already in the form it would be saved in.
        foreach (RoleDefinition::all() as $role) {
            $this->assertSame(PermissionCatalog::normalise($role->code, $role->department, $role->permissions), $role->permissions, $role->code);
        }
    }

    public function test_no_ship_role_can_be_given_a_delete(): void
    {
        $ship = PermissionCatalog::keysFor('ship');
        foreach ($ship as $key) {
            $this->assertStringNotContainsString('delete', $key);
        }
        $this->assertNotContains('trash.use', $ship);
        $this->assertNotContains('users.view', $ship);

        $role = $this->createRole(['name' => 'Bosun', 'department' => 'ship']);
        $this->post("/home/roles/{$role->id}/update", ['name' => 'Bosun', 'permissions' => ['certificates.delete']])->assertSessionHasErrors();
        $this->assertSame([], $role->fresh()->permissions);
    }

    public function test_only_a_super_admin_reaches_the_roles_page(): void
    {
        $master = $this->role('master');
        foreach (['gm-srd', 'am-ssm', 'master'] as $code) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->makeUser($code, $code === 'master' ? $this->vesselId : null));
            $this->get('/home/roles')->assertForbidden();
            $this->get("/home/roles/{$master->id}")->assertForbidden();
            $this->post('/home/roles', ['name' => 'X', 'department' => 'ssm'])->assertForbidden();
            foreach (['update', 'reset', 'toggle'] as $action) {
                $this->post("/home/roles/{$master->id}/{$action}")->assertForbidden();
            }
        }
        $this->assertSame(17, RoleDefinition::count());
        $this->assertSame(0, RoleDefinitionChange::count());
    }

    public function test_the_pages_open(): void
    {
        $this->get('/home/roles')->assertOk()->assertSee('GM (SRD)')->assertSee('A change applies from the next page')->assertDontSee('Not in effect yet')
            ->assertSee('<td>Full access</td>', false)->assertSeeText(count($this->role('gm-srd')->permissions).' of ')->assertDontSee('raw_block')->assertDontSee('$tickable');
        foreach (RoleDefinition::all() as $role) {
            $this->get("/home/roles/{$role->id}")->assertOk()->assertSee($role->name);
        }
        $this->get('/home/roles/'.$this->role('super-admin')->id)->assertDontSee('Save Role');
    }

    public function test_a_role_is_created_from_another_within_its_department(): void
    {
        $role = $this->createRole(['name' => 'Deck Cadet', 'department' => 'ship', 'copy_from' => $this->role('super-admin')->id]);

        $this->assertSame('custom-deck-cadet', $role->code);
        $this->assertFalse($role->is_builtin);
        $this->assertContains('certificates.edit', $role->permissions);
        $this->assertSame([], array_diff($role->permissions, PermissionCatalog::keysFor('ship')));
        $this->assertSame('created', $role->history()->first()->action);
    }

    public function test_a_new_role_never_takes_a_name_or_code_already_in_use(): void
    {
        $this->post('/home/roles', ['name' => ' master ', 'department' => 'ship'])->assertSessionHasErrors('name');
        $this->post('/home/roles', ['name' => 'Boss', 'department' => 'admin'])->assertSessionHasErrors('department');

        $this->assertSame('custom-admin', $this->createRole(['name' => 'Admin'])->code);
        $this->assertSame('custom-admin-2', $this->createRole(['name' => 'Admin!'])->code);
    }

    public function test_saving_adds_the_view_a_permission_needs_and_records_the_change(): void
    {
        $role = $this->createRole();
        $this->post("/home/roles/{$role->id}/update", ['name' => 'Stores Lead', 'permissions' => ['certificates.edit']])->assertSessionHasNoErrors();

        $role->refresh();
        $this->assertSame(['certificates.view', 'certificates.edit'], $role->permissions);
        $change = $role->history()->first();
        $this->assertSame($this->admin->id, $change->user_id);
        $this->assertSame(['Store Manager', 'Stores Lead'], $change->changes['name']);
        $this->assertSame(['certificates.view', 'certificates.edit'], $change->changes['added']);

        $this->post("/home/roles/{$role->id}/update", ['name' => 'Stores Lead', 'permissions' => ['certificates.edit']]);
        $this->assertSame(2, $role->history()->count(), 'saving without a change records nothing');
        $this->get("/home/roles/{$role->id}")->assertOk()->assertSee('Renamed from Store Manager to Stores Lead');
    }

    public function test_an_approver_keeps_sight_of_requisitions_and_can_be_reset(): void
    {
        $gm = $this->role('gm-srd');
        $this->post("/home/roles/{$gm->id}/update", ['name' => 'Renamed', 'permissions' => []])->assertSessionHasNoErrors();
        $gm->refresh();
        $this->assertSame(['requisitions.view', 'service_requisitions.view'], $gm->permissions);
        $this->assertSame('GM (SRD)', $gm->name, 'a built-in role is not renamed');

        $this->post("/home/roles/{$gm->id}/reset")->assertRedirect();
        $this->assertSame(PermissionCatalog::defaultsFor('gm-srd'), $gm->fresh()->permissions);
    }

    public function test_the_super_admin_role_cannot_be_changed(): void
    {
        $role = $this->role('super-admin');
        $this->post("/home/roles/{$role->id}/update", ['permissions' => []])->assertForbidden();
        $this->post("/home/roles/{$role->id}/reset")->assertForbidden();
        $this->post("/home/roles/{$role->id}/toggle")->assertStatus(422);
        $this->assertSame(PermissionCatalog::defaultsFor('super-admin'), $role->fresh()->permissions);
    }

    public function test_a_custom_role_is_switched_off_only_when_nobody_has_it(): void
    {
        $role = $this->createRole();
        $user = $this->makeUser($role->code, null, 'ssm');
        $this->post("/home/roles/{$role->id}/toggle")->assertSessionHasErrors('role');
        $this->assertTrue($role->fresh()->is_active);

        Role::where('user_id', $user->id)->update(['status' => false]);
        $this->post("/home/roles/{$role->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse($role->fresh()->is_active);
        $this->post("/home/roles/{$role->id}/toggle");
        $this->assertTrue($role->fresh()->is_active);
    }
}
