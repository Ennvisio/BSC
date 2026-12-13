<?php

namespace Tests\Feature\Security;

use App\Order;
use App\Role;
use App\RoleDefinition;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/** Menus, pages and the user form follow the Roles page (docs/role-permissions-proposal.md, step 2). */
class RolePermissionsTest extends TestCase
{
    use BuildsRequisitionSchema;

    /**
     * Signed-in routes with no permission on purpose: everyone's own pages, the
     * catalog the requisition picker reads, and workflow actions that the
     * controllers decide by whose turn it is.
     */
    private const OPEN = [
        'home', 'profile', 'change/password', 'change/file', 'home/item', 'item/{id}', 'get-items/{cat_id}',
        'catalog/browse', 'catalog/browse/children/{parentId?}', 'catalog/browse/items/{groupId}',
        'catalog/browse/category-items/{categoryId}', 'catalog/browse/search', 'ports/search',
        'attachments/{attachment}/view', 'attachments/upload',
        'order/approve', 'order/reject', 'order/forward', 'order/assign', 'order/{order}/official-remarks', 'order/{order}/form-part/{part}',
        'procurement/{order}/complete', 'item-qty/update', 'single-qty/update',
        'service-requisition/approve', 'service-requisition/delegate', 'service-requisition/reject', 'service-procurement/{serviceRequisition}/complete',
        // Superadmin only, checked in HomeController (ADR-004, PD-71).
        'user/store', 'user/delete',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['navisuite.mode' => 'cloud', 'navisuite.vessel_id' => null]);
        $this->buildRequisitionSchema();
        $this->migrateRoles();
    }

    private function migrateRoles(): void
    {
        Artisan::call('migrate', ['--path' => [database_path('migrations/2026_12_13_100000_create_role_definitions_tables.php')], '--realpath' => true, '--force' => true]);
    }

    private function customRole(string $department, array $permissions, string $code = 'custom-test'): RoleDefinition
    {
        return RoleDefinition::create(['code' => $code, 'name' => $code === 'custom-test' ? 'Test Role' : $code, 'department' => $department, 'is_builtin' => false, 'is_active' => true, 'permissions' => $permissions]);
    }

    private function signIn(string $role, ?int $vesselId = null, ?string $type = null): User
    {
        $this->app['auth']->forgetGuards();
        $type ??= Role::TYPE_BY_ROLE[$role] ?? RoleDefinition::where('code', $role)->value('department');
        $user = $this->makeUser($role, $vesselId ?? ($type === 'ship' ? $this->vesselId : null), $type);
        $this->actingAs($user);

        return $user;
    }

    private function userForm(array $data): array
    {
        return $data + ['User_Name' => 'New Person', 'email' => 'new@example.test', 'password' => 'secret12', 'password_confirmation' => 'secret12', 'Vessel_Name' => 0, 'user_type' => 'srd'];
    }

    public function test_every_signed_in_route_has_a_rule_or_is_listed_as_open(): void
    {
        $missing = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! in_array('web', $route->gatherMiddleware(), true) || ! str_starts_with((string) $route->getActionName(), 'App\\Http\\Controllers\\')
                || str_contains($route->getActionName(), '\\Auth\\')) {
                continue;
            }
            $ruled = collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (preg_match('/^member(:|$)/', $m) || str_starts_with($m, 'permission:') || str_starts_with($m, 'role:')));
            if (! $ruled && ! in_array($route->uri(), self::OPEN, true)) {
                $missing[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_a_built_in_role_gains_and_loses_access_as_soon_as_it_is_saved(): void
    {
        $this->signIn('chief-officer');
        $this->get('/home/certificate')->assertForbidden();

        $role = RoleDefinition::where('code', 'chief-officer')->firstOrFail();
        $role->update(['permissions' => [...array_diff($role->permissions, ['budget_groups.manage']), 'certificates.view']]);

        $this->get('/home/certificate')->assertOk()
            ->assertSee('href="'.url('/home/certificate').'"', false)
            ->assertDontSee('href="'.url('/home/budget-group').'"', false)
            ->assertDontSee('Add New Certificate</button>', false);
        $this->get('/home/budget-group')->assertForbidden();
        $this->postJson('/certificate/store', [])->assertForbidden();
    }

    public function test_without_the_table_built_in_roles_keep_their_access_and_others_get_none(): void
    {
        Schema::drop('role_definition_changes');
        Schema::drop('role_definitions');

        $this->signIn('master');
        $this->get('/home/certificate')->assertOk();
        $this->signIn('custom-unknown', $this->vesselId, 'ship');
        $this->get('/home/certificate')->assertForbidden();
        $this->get('/pending/requisition')->assertForbidden();
    }

    public function test_a_custom_office_role_opens_only_what_is_ticked(): void
    {
        $this->customRole('srd', ['certificates.view', 'requisitions.view', 'equipment.view']);
        $order = $this->makeOrder(['status' => 'pending']);
        $this->signIn('custom-test');

        $this->get('/home')->assertOk()->assertSee('Test Role')
            ->assertSee('href="'.url('/home/certificate').'"', false)
            ->assertSee('href="'.url('/home/order').'"', false)
            ->assertDontSee('href="'.url('/home/survey').'"', false)
            ->assertDontSee('href="'.url('/home/user').'"', false);
        $this->get('/home/certificate')->assertOk();
        $this->get('/home/order')->assertOk()->assertSee($order->req_no);
        $this->get('/pending/requisition')->assertRedirect(route('get.all.order', ['status' => 'pending']));
        $this->get('/approved/requisition')->assertRedirect(route('get.all.order'));
        foreach (['/home/survey', '/home/vessel', '/home/user', '/home/trash', '/inventory/stock', '/stock/report', '/pms', '/service-requisitions', '/home/roles', '/catalog/import'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->postJson('/vessel/equipment/store', ['vessel_id' => $this->vesselId, 'name' => 'Pump'])->assertForbidden();
        $this->postJson('/certificate/delete', ['id' => 1])->assertForbidden();
    }

    public function test_a_custom_role_cannot_act_on_a_requisition(): void
    {
        $this->customRole('ssm', ['requisitions.view']);
        $order = $this->makeOrder(['status' => 'pending']);
        $this->makeOrderApproval($order->id);
        $before = DB::table('order_approvals')->where('order_id', $order->id)->first();
        $this->signIn('custom-test');

        $this->assertFalse($order->fresh()->hasPendingActionFor('custom-test', auth()->id()));
        $this->postJson('/order/approve', ['id' => $order->id]);
        $this->postJson('/order/reject', ['id' => $order->id, 'reason' => 'No']);
        $this->get('/requisition/create')->assertRedirect('/home');
        $this->assertEquals($before, DB::table('order_approvals')->where('order_id', $order->id)->first());
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_a_custom_ship_role_sees_only_its_own_vessel(): void
    {
        $other = $this->makeVessel('MT OTHER');
        $this->customRole('ship', ['requisitions.view', 'certificates.view', 'stock.view', 'consumption.view']);
        $own = $this->makeOrder(['req_no' => 'OWN-1', 'status' => 'pending', 'ord_status' => true]);
        $foreign = $this->makeOrder(['req_no' => 'OTHER-1', 'vessel_id' => $other->id, 'status' => 'pending', 'ord_status' => true]);
        $this->signIn('custom-test');

        foreach (['/pending/requisition', '/home/order', '/home/order?ship_id='.$other->id] as $page) {
            $this->get($page)->assertOk()->assertSee($own->req_no)->assertDontSee($foreign->req_no);
        }
        $this->get('/order/detail/'.$foreign->id)->assertForbidden();
        $this->get('/home/certificate')->assertOk()->assertSee('MT TEST VESSEL')->assertDontSee('MT OTHER');
        $this->get('/home/survey')->assertForbidden();
        $this->get('/stock/consumption/create')->assertForbidden();
    }

    public function test_the_old_requisition_search_keeps_ship_users_on_their_own_vessel(): void
    {
        $other = $this->makeVessel('MT OTHER');
        $own = $this->makeOrder(['req_no' => 'OWN-1', 'ord_status' => true]);
        $foreign = $this->makeOrder(['req_no' => 'OTHER-1', 'vessel_id' => $other->id, 'ord_status' => true]);

        $this->signIn('master');
        $this->post('/search/order', ['ship_id' => $other->id])->assertOk()->assertSee($own->req_no)->assertDontSee($foreign->req_no);
        $this->signIn('gm-srd');
        $this->post('/search/order', ['ship_id' => $other->id])->assertOk()->assertSee($foreign->req_no);
    }

    public function test_a_stored_delete_permission_never_reaches_a_ship_role(): void
    {
        $this->customRole('ship', ['certificates.view', 'certificates.delete', 'users.view']);
        $this->signIn('custom-test');

        $this->assertSame(['certificates.view'], app(\App\Support\Access::class)->permissionsOf(auth()->user()));
        $this->postJson('/certificate/delete', ['id' => 1])->assertForbidden();
    }

    public function test_a_switched_off_role_opens_nothing(): void
    {
        $this->customRole('srd', ['certificates.view'])->update(['is_active' => false]);
        $this->signIn('custom-test');

        $this->get('/home/certificate')->assertForbidden();
        $this->get('/home')->assertOk()->assertSee('cannot open any pages yet');
    }

    public function test_attachments_need_a_permission_for_what_they_belong_to(): void
    {
        $attachment = $this->makeAttachment($this->makeUser('chief-officer', $this->vesselId)->id);
        $this->customRole('srd', ['certificates.view'], 'custom-none');
        $this->customRole('srd', ['requisitions.view'], 'custom-req');

        $this->assertFalse($attachment->isViewableBy($this->signIn('custom-none')));
        $this->assertTrue($attachment->isViewableBy($this->signIn('custom-req')));
        $this->assertTrue($attachment->isViewableBy($this->signIn('am-ssm')));
    }

    public function test_super_admin_gives_a_custom_role_to_a_user(): void
    {
        $this->customRole('ssm', ['certificates.view']);
        $this->signIn('super-admin');

        $this->get('/home/user')->assertOk()->assertSee('value="custom-test"', false)->assertDontSee('value="operator"', false);
        $this->post('/user/store', $this->userForm(['User_Role' => 'custom-test']))->assertOk()->assertJsonPath('2.role_name', 'Test Role');

        $role = Role::where('role', 'custom-test')->firstOrFail();
        $this->assertSame('ssm', $role->getRawOriginal('user_type'), 'the role decides the department, not the form');
        $this->assertNull($role->vessel_id);
    }

    public function test_the_user_form_refuses_unknown_and_switched_off_roles_and_a_ship_role_without_a_vessel(): void
    {
        $this->customRole('srd', [], 'custom-off')->update(['is_active' => false]);
        $this->customRole('ship', ['certificates.view']);
        $this->signIn('super-admin');

        foreach (['made-up', 'custom-off'] as $code) {
            $this->postJson('/user/store', $this->userForm(['User_Role' => $code]))->assertStatus(422)->assertJsonValidationErrors('User_Role');
        }
        $this->postJson('/user/store', $this->userForm(['User_Role' => 'custom-test']))->assertStatus(422)->assertJsonValidationErrors('Vessel_Name');
        $this->assertSame(0, User::where('email', 'new@example.test')->count(), 'nothing is saved when the form is refused');

        $this->postJson('/user/store', $this->userForm(['User_Role' => 'custom-test', 'Vessel_Name' => $this->vesselId]))->assertOk();
        $this->assertSame('ship', Role::where('role', 'custom-test')->firstOrFail()->getRawOriginal('user_type'));
    }

    public function test_a_custom_ship_role_is_refused_for_a_vessel_with_its_own_server(): void
    {
        if (! Schema::hasColumn('vessels', 'offline_enabled_at')) {
            Schema::table('vessels', fn (Blueprint $table) => $table->timestamp('offline_enabled_at')->nullable());
        }
        DB::table('vessels')->where('id', $this->vesselId)->update(['offline_enabled_at' => now()]);
        $this->customRole('ship', ['certificates.view']);
        $this->signIn('super-admin');

        $this->postJson('/user/store', $this->userForm(['User_Role' => 'custom-test', 'Vessel_Name' => $this->vesselId]))->assertStatus(422)->assertJsonValidationErrors('User_Role');
        $this->postJson('/user/store', $this->userForm(['User_Role' => 'chief-officer', 'Vessel_Name' => $this->vesselId]))->assertOk();
    }

    public function test_only_a_superadmin_reaches_a_superadmin_account(): void
    {
        $admin = $this->makeUser('super-admin', null, null, 'admin@example.test');
        $admin->update(['password' => Hash::make('old-secret')]);
        $this->signIn('gm-srd');
        $_POST['user_id'] = $admin->id;

        $this->get('/user/'.$admin->id)->assertForbidden();
        $this->postJson('/user/update', ['user_id' => $admin->id, 'User_Name' => 'X', 'email' => 'mine@example.test', 'User_Role' => 'super-admin', 'Vessel_Name' => 0])->assertForbidden();
        unset($_POST['user_id']);
        $this->assertSame('admin@example.test', $admin->fresh()->email);
    }
}
