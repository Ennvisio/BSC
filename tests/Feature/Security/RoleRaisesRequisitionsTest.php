<?php

namespace Tests\Feature\Security;

use App\Order;
use App\Role;
use App\RoleDefinition;
use App\ServiceRequisition;
use App\Support\Access;
use App\Support\PermissionCatalog;
use App\Support\RequisitionRaiser;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/** A ship role made on the Roles page raises requisitions for Deck or Engine (docs/role-permissions-proposal.md, section 8). */
class RoleRaisesRequisitionsTest extends TestCase
{
    use BuildsRequisitionSchema;

    private const ALL = ['requisitions.view', 'service_requisitions.view', 'requisitions.raise', 'service_requisitions.raise'];

    /** side, who reviews first, the other reviewer, the status, the column signed */
    public static function sides(): array
    {
        return [
            'deck' => ['raise.deck', 'master', 'chief-engineer', 'approved by chief-officer', 'cheif_ofcr_app', 'second_eng_app'],
            'engine' => ['raise.engine', 'chief-engineer', 'master', 'approved by second-engineer', 'second_eng_app', 'cheif_ofcr_app'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['navisuite.mode' => 'cloud', 'navisuite.vessel_id' => null]);
        $this->buildRequisitionSchema();
        Artisan::call('migrate', ['--path' => [
            database_path('migrations/2026_12_13_100000_create_role_definitions_tables.php'),
            database_path('migrations/2026_09_22_110000_create_vessel_equipment_table.php'),
            database_path('migrations/2026_09_23_160000_add_kind_to_budget_groups_table.php'),
            ...glob(database_path('migrations/*_service_requisition*.php')),
        ], '--realpath' => true, '--force' => true]);
        // The real migration fills these with MySQL-only SQL.
        Schema::table('vessel_certificates', function (Blueprint $table) {
            $table->string('title')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
        });
    }

    private function role(array $permissions, string $department = 'ship'): RoleDefinition
    {
        request()->attributes->remove(Access::class);

        return RoleDefinition::updateOrCreate(['code' => 'custom-bosun'], ['name' => 'Bosun & Crew', 'department' => $department, 'is_builtin' => false, 'is_active' => true, 'permissions' => $permissions]);
    }

    private function signIn(string $role, ?int $vesselId = null): User
    {
        $this->app['auth']->forgetGuards();
        $type = Role::TYPE_BY_ROLE[$role] ?? 'ship';
        $user = $this->makeUser($role, $vesselId ?? ($type === 'ship' ? $this->vesselId : null), $type);
        $this->actingAs($user);

        return $user;
    }

    /** The draft as the wizard leaves it, submitted through the real page. */
    private function submitAs(User $user): Order
    {
        $order = $this->makeOrder(['status' => 'draft', 'ord_status' => false, 'created_by' => $user->id, 'created_by_role' => $user->role->role]);
        DB::table('order_approvals')->where('order_id', $order->id)->delete(); // a draft has none yet
        DB::table('order_form_parts')->insert(['order_id' => $order->id, 'part' => 'A', 'form_version' => 1, 'answers' => '{}', 'completed_at' => now(), 'filled_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->post("/requisition/{$order->id}/submit")->assertRedirect('/pending/requisition');

        return $order->fresh();
    }

    #[DataProvider('sides')]
    public function test_an_item_requisition_follows_its_side_and_is_received_by_the_role(string $side, string $reviewer, string $other, string $status, string $signed, string $unsigned): void
    {
        $this->role([...self::ALL, $side]);
        $raiser = $this->signIn('custom-bosun');
        $this->get('/home')->assertOk()->assertSee('Add Requisition')->assertSee('Add Service Requisition');
        $this->get('/requisition/create')->assertOk();
        $this->get('/pending/requisition')->assertOk()->assertSee('Add Requisition');

        $order = $this->submitAs($raiser);
        $this->get('/pending/requisition')->assertOk()->assertSee('Requisition '.$order->req_no.' submitted successfully!');
        $this->get('/pending/requisition')->assertDontSee('submitted successfully!');
        $this->assertSame([$status, 'custom-bosun'], [$order->status, $order->created_by_role]);
        $this->assertSame($raiser->id, (int) $order->orderApproval->$signed);
        $this->assertNull($order->orderApproval->$unsigned);
        $this->assertSame('Bosun & Crew', $order->signatories()[0]['role']);

        // Not theirs to approve, nor the other side's.
        $this->postJson('/order/approve', ['id' => $order->id]);
        $this->signIn($other);
        $this->assertFalse($order->fresh()->hasPendingActionFor($other, auth()->id()));
        $master = $this->signIn($reviewer);
        $this->get('/pending/requisition')->assertOk()->assertSee($order->req_no);
        $column = $reviewer === 'master' ? 'master_app' : 'chief_eng_app';
        $this->assertNull($order->orderApproval()->first()->$column);
        $this->postJson('/order/approve', ['id' => $order->id])->assertOk();
        $this->assertSame($master->id, (int) $order->orderApproval()->first()->$column);

        // Receipt goes back to the role that raised it.
        DB::table('orders')->where('id', $order->id)->update(['status' => 'delivered']);
        $order = $order->fresh();
        $this->assertSame(['custom-bosun', 'Bosun & Crew'], [$order->receiptConfirmerRole(), $order->receiptConfirmerLabel()]);
        $this->postJson('/order/approve', ['id' => $order->id]);
        $this->assertSame('delivered', $order->fresh()->status);
        $this->actingAs($raiser);
        $this->assertTrue($order->hasPendingActionFor('custom-bosun', $raiser->id));
        $this->get('/order/detail/'.$order->id)->assertOk();
        $this->postJson('/order/approve', ['id' => $order->id])->assertOk();
        $this->assertSame('received', $order->fresh()->status);
    }

    #[DataProvider('sides')]
    public function test_a_service_requisition_follows_its_side(string $side, string $reviewer, string $other, string $status, string $signed, string $unsigned): void
    {
        $this->role([...self::ALL, $side]);
        $raiser = $this->signIn('custom-bosun');
        $this->get('/service-requisition/create')->assertOk()->assertSee('data-reviewer="'.($reviewer === 'master' ? 'Master' : 'Chief Engineer').'"', false);
        $this->get('/service-requisitions')->assertOk()->assertSee('Add Service Requisition');

        $budget = DB::table('budget_groups')->where('kind', 'service')->value('id')
            ?? DB::table('budget_groups')->insertGetId(['name' => 'Shore Repair', 'kind' => 'service', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
        $pump = DB::table('vessel_equipment')->insertGetId(['vessel_id' => $this->vesselId, 'name' => 'Pump', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
        $form = ['service_type' => 'shore_repair', 'budget_group_id' => $budget, 'description' => 'Overhaul', 'equipment_id' => [$pump], 'equipment_qty' => [1]];
        foreach ([[], ['title' => '   '], ['title' => str_repeat('x', 256)]] as $bad) {
            $this->postJson('/service-requisition', $bad + $form)->assertStatus(422)->assertJsonValidationErrors('title');
        }
        $this->assertSame(0, ServiceRequisition::count());
        $this->postJson('/service-requisition', ['title' => 'Pump <overhaul>'] + $form)->assertOk();

        $requisition = ServiceRequisition::latest('id')->firstOrFail();
        $this->assertSame([$status, 'custom-bosun'], [$requisition->status, $requisition->created_by_role]);
        $approval = DB::table('service_requisition_approvals')->where('service_requisition_id', $requisition->id)->first();
        $this->assertSame([$raiser->id, null], [(int) $approval->$signed, $approval->$unsigned]);
        $this->assertSame('Bosun & Crew', $requisition->receiptConfirmerLabel());
        $this->get('/service-requisition/'.$requisition->id)->assertOk()->assertSee('Bosun & Crew')->assertSee('<h1 class="od-req-title">Pump &lt;overhaul&gt;</h1>', false);
        $this->get("/service-requisition/{$requisition->id}/print")->assertOk()->assertSee('<b>Requisition Title:</b> Pump &lt;overhaul&gt;', false);

        $this->signIn($other);
        $this->assertFalse($requisition->fresh()->hasPendingActionFor($other, auth()->id()));
        $this->signIn($reviewer);
        $this->postJson('/service-requisition/approve', ['id' => $requisition->id])->assertOk();
        $column = $reviewer === 'master' ? 'master_app' : 'chief_eng_app';
        $this->assertSame(auth()->id(), (int) DB::table('service_requisition_approvals')->where('service_requisition_id', $requisition->id)->value($column));
    }

    public function test_a_service_requisition_is_delegated_only_to_an_active_account(): void
    {
        $officer = $this->makeUser('chief-officer', $this->vesselId);
        $id = DB::table('service_requisitions')->insertGetId(['vessel_id' => $this->vesselId, 'req_no' => 'SR-1', 'req_date' => now(), 'service_type' => 'shore_repair', 'description' => 'x', 'status' => 'approved by master', 'is_submitted' => true, 'created_by' => $officer->id, 'created_by_role' => 'chief-officer', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_requisition_approvals')->insert(['service_requisition_id' => $id, 'cheif_ofcr_app' => $officer->id, 'master_app' => $officer->id]);
        $off = $this->makeUser('superintendent-srd');
        $on = $this->makeUser('superintendent-srd');
        DB::table('roles')->where('user_id', $off->id)->update(['status' => false]);
        $this->signIn('gm-srd');

        $this->get('/service-requisition/'.$id)->assertOk()->assertSee('Approve and delegate this requisition?')
            ->assertSee('<option value="'.$on->id.'">', false)->assertDontSee('<option value="'.$off->id.'">', false);
        $this->postJson('/service-requisition/delegate', ['id' => $id, 'assigned_to' => $off->id])->assertStatus(422);
        $this->assertNull(ServiceRequisition::find($id)->procurement_stage);
        $this->postJson('/service-requisition/delegate', ['id' => $id, 'assigned_to' => $on->id])->assertOk();
    }

    /** A service requisition the Master has approved, so it is with GM (SRD). */
    private function serviceWithGm(array $approval = [], array $requisition = []): ServiceRequisition
    {
        $officer = $this->makeUser('chief-officer', $this->vesselId);
        $id = DB::table('service_requisitions')->insertGetId($requisition + ['vessel_id' => $this->vesselId, 'req_no' => 'SR-'.uniqid(), 'req_date' => now(), 'service_type' => 'shore_repair', 'description' => 'x', 'status' => 'approved by master', 'is_submitted' => true, 'created_by' => $officer->id, 'created_by_role' => 'chief-officer', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('service_requisition_approvals')->insert($approval + ['service_requisition_id' => $id, 'cheif_ofcr_app' => $officer->id, 'master_app' => $officer->id]);

        return ServiceRequisition::findOrFail($id);
    }

    public function test_gm_srd_approves_a_service_requisition_only_by_delegating_it(): void
    {
        $requisition = $this->serviceWithGm();
        $id = $requisition->id;
        $named = $this->makeUser('agm-srd');
        $other = $this->makeUser('agm-srd');
        $gm = $this->signIn('gm-srd');

        $this->get('/service-requisition/'.$id)->assertOk()->assertSee('Approve &amp; Delegate', false)->assertDontSee('id="sr-approve"', false);

        // No officer named: refused, and nothing is saved.
        $this->postJson('/service-requisition/approve', ['id' => $id])->assertStatus(422);
        $this->postJson('/service-requisition/delegate', ['id' => $id])->assertStatus(422);
        $fresh = $requisition->fresh();
        $this->assertSame(['approved by master', null, null], [$fresh->status, $fresh->procurement_stage, $fresh->approval->gm_app]);

        $this->postJson('/service-requisition/delegate', ['id' => $id, 'assigned_to' => $named->id])->assertOk();
        $fresh = $requisition->fresh();
        $this->assertSame(['administrative_approval', 'Administrative Approval'], [$fresh->procurement_stage, $fresh->currentStageLabel()]);
        $this->assertSame([$gm->id, $named->id], [(int) $fresh->approval->gm_app, (int) $fresh->approval->assigned_to_srd]);
        $this->assertFalse($fresh->hasPendingActionFor('gm-srd', $gm->id));
        $this->assertFalse($fresh->hasPendingActionFor('agm-srd', $other->id));

        // GM's signature does not stop the named officer or the later stages.
        $this->actingAs($named);
        $this->postJson("/service-procurement/{$id}/complete", ['stage' => 'administrative_approval'])->assertOk();
        $fresh = $requisition->fresh();
        $this->assertSame('tendering', $fresh->procurement_stage);
        $this->assertSame(['Chief Officer', 'Master', 'GM (SRD)', 'AGM (SRD)'], array_column($fresh->signatories(), 'role'));
        $this->assertTrue($fresh->hasPendingActionFor('agm-srd', $named->id));

        // Nor the officer on board who confirms the work.
        DB::table('service_requisitions')->where('id', $id)->update(['procurement_stage' => 'receipt_verification']);
        $raiser = $this->signIn('chief-officer');
        $this->assertTrue($requisition->fresh()->hasPendingActionFor('chief-officer', $raiser->id));
    }

    public function test_a_service_requisition_approved_without_an_officer_can_still_be_delegated(): void
    {
        $firstGm = $this->makeUser('gm-srd');
        $officer = $this->makeUser('dgm-srd');
        $requisition = $this->serviceWithGm(['gm_app' => $firstGm->id], ['status' => 'approved by gm-srd']);
        $id = $requisition->id;
        $this->assertSame('Approved by GM (SRD) — Awaiting Delegation', $requisition->currentStageLabel());
        foreach (['master', 'chief-engineer', 'dgm-srd'] as $role) {
            $this->assertFalse($requisition->hasPendingActionFor($role, $officer->id), $role);
        }

        $this->signIn('gm-srd');
        $this->get('/service-requisition/'.$id)->assertOk()->assertSee('Approve &amp; Delegate', false);
        $this->postJson('/service-requisition/delegate', ['id' => $id, 'assigned_to' => $officer->id])->assertOk();

        $fresh = $requisition->fresh();
        $this->assertSame('administrative_approval', $fresh->procurement_stage);
        $this->assertSame($firstGm->id, (int) $fresh->approval->gm_app, 'the original approval is kept');
        $this->assertTrue($fresh->hasPendingActionFor('dgm-srd', $officer->id));
    }

    public function test_a_service_requisition_from_before_the_title_shows_and_prints_without_one(): void
    {
        $id = $this->serviceWithGm()->id;
        $this->signIn('gm-srd');
        $this->get('/service-requisition/'.$id)->assertOk()->assertSee('<h1 class="od-title">', false)->assertDontSee('<h1 class="od-req-title">', false);
        $this->get("/service-requisition/{$id}/print")->assertOk()->assertDontSee('Requisition Title:');
    }

    public function test_the_master_still_has_the_plain_approve_button(): void
    {
        $requisition = $this->serviceWithGm(['master_app' => null], ['status' => 'approved by chief-officer']);
        $this->signIn('master');
        $this->get('/service-requisition/'.$requisition->id)->assertOk()->assertSee('id="sr-approve"', false)->assertDontSee('Approve &amp; Delegate', false);
        $this->postJson('/service-requisition/approve', ['id' => $requisition->id])->assertOk()->assertJsonPath('message', 'Approved and forwarded to GM (SRD).');
    }

    public function test_confirming_delivery_says_so(): void
    {
        $this->role([...self::ALL, 'raise.deck']);
        $this->signIn('custom-bosun');
        $officer = $this->makeUser('am-ssm');
        $order = $this->makeOrder(['status' => 'assigned', 'created_by_role' => 'custom-bosun', 'procurement_stage' => 'delivery', 'approval' => ['cheif_ofcr_app' => 1, 'master_app' => 1, 'gm_app' => 1, 'dgm_app_ssm' => 1, 'assigned_to_ssm' => $officer->id]]);
        $this->actingAs($officer);
        $this->postJson('/order/approve', ['id' => $order->id])->assertOk()->assertJsonPath('0', 'Delivery confirmed. It now waits for the Bosun & Crew to confirm receipt.');
        $this->assertSame('delivered', $order->fresh()->status);
    }

    /** One of each kind and state by the role, and the same by the Chief Officer. */
    private function mixedRequisitions(): void
    {
        $by = $this->makeUser('chief-officer', $this->vesselId)->id;
        foreach (['custom-bosun' => 'MINE', 'chief-officer' => 'THEIRS'] as $role => $mark) {
            foreach (['approved by chief-officer' => 'P', 'delivered' => 'D', 'received' => 'R', 'rejected' => 'X'] as $status => $n) {
                $this->makeOrder(['status' => $status, 'req_no' => "ITEM-{$mark}-{$n}", 'created_by' => $by, 'created_by_role' => $role, 'rejected_by_role' => $n === 'X' ? 'master' : null]);
            }
            foreach (['P' => null, 'D' => 'receipt_verification', 'R' => 'invoice_verification', 'X' => null] as $n => $stage) {
                $id = DB::table('service_requisitions')->insertGetId(['vessel_id' => $this->vesselId, 'req_no' => "SERV-{$mark}-{$n}", 'req_date' => now(), 'service_type' => 'shore_repair', 'description' => 'x', 'status' => $n === 'X' ? 'rejected' : 'approved by master', 'procurement_stage' => $stage, 'is_submitted' => true, 'created_by' => $by, 'created_by_role' => $role, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('service_requisition_approvals')->insert(['service_requisition_id' => $id, 'cheif_ofcr_app' => $by]);
            }
        }
    }

    /** Every card on the home page says $each, and its list holds as many. */
    private function assertCards(int $each, bool $seesTheirs): void
    {
        $counts = $this->get('/home')->assertOk()->viewData('counts');
        $this->assertSame(['Item Requisition', 'Service Requisition'], array_keys($counts));
        foreach ($counts as $heading => $cards) {
            foreach (['pending' => 'P', 'delivered' => 'D', 'received' => 'R', 'rejected' => 'X'] as $status => $n) {
                $this->assertSame($each, $cards[$status][0], "$heading $status");
                $mark = $heading === 'Item Requisition' ? 'ITEM' : 'SERV';
                $list = $this->get($cards[$status][1])->assertOk()->assertSee("{$mark}-MINE-{$n}");
                $seesTheirs ? $list->assertSee("{$mark}-THEIRS-{$n}") : $list->assertDontSee("{$mark}-THEIRS");
            }
        }
    }

    public function test_a_raising_role_counts_and_lists_only_what_it_raised(): void
    {
        $this->role([...self::ALL, 'raise.deck']);
        $this->mixedRequisitions();
        $this->signIn('custom-bosun');

        $this->assertCards(1, false);
        $this->get('/home')->assertDontSee('<div class="srd-stat-label">Add Requisition</div>', false); // the menu has the links
        foreach (['/home/order', '/approved/requisition', '/service-requisitions', '/service-requisitions/pending', '/service-requisitions/approved', '/service-requisitions/rejected'] as $page) {
            $this->get($page)->assertOk()->assertSee('-MINE-')->assertDontSee('-THEIRS-');
        }
        $this->post('/search/order', [])->assertOk()->assertSee('ITEM-MINE-P')->assertDontSee('-THEIRS-');
    }

    public function test_a_role_that_only_views_counts_and_lists_its_whole_vessel_and_an_office_role_the_fleet(): void
    {
        $this->role(['requisitions.view', 'service_requisitions.view']);
        $this->mixedRequisitions();
        $this->signIn('custom-bosun');
        $this->assertCards(2, true);

        $this->role(['requisitions.view', 'service_requisitions.view'], 'srd');
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->makeUser('custom-bosun', null, 'srd'));
        $this->assertCards(2, true);

        $this->role(['certificates.view'], 'srd');
        $this->assertSame([], $this->get('/home')->assertOk()->assertSee('<div class="srd-stat-label">Certificates</div>', false)->viewData('counts'));
    }

    public function test_the_chief_officers_lists_are_unchanged(): void
    {
        $this->role([...self::ALL, 'raise.deck']);
        $this->mixedRequisitions();
        $this->signIn('chief-officer');
        $this->get('/pending/requisition')->assertOk()->assertSee('ITEM-THEIRS-P')->assertDontSee('ITEM-MINE-P');
        $this->get('/service-requisitions')->assertOk()->assertSee('SERV-THEIRS-P')->assertSee('SERV-MINE-P');
    }

    public function test_each_kind_has_its_own_permission(): void
    {
        $this->role(['requisitions.view', 'service_requisitions.view', 'requisitions.raise', 'raise.deck']);
        $this->signIn('custom-bosun');
        $this->get('/requisition/create')->assertOk();
        $this->get('/service-requisition/create')->assertRedirect('/home');
        $this->postJson('/service-requisition', [])->assertRedirect('/home');
        $this->get('/home')->assertSee('Add Requisition')->assertDontSee('Add Service Requisition');

        $this->postJson('/order/store', [])->assertForbidden(); // the old one-page form

        $this->role(['requisitions.view', 'service_requisitions.view']);
        $this->get('/requisition/create')->assertRedirect('/home');
        $this->get('/home')->assertDontSee('Add Requisition');
    }

    public function test_the_built_in_officers_still_raise_and_nobody_else_does(): void
    {
        foreach (array_keys(Role::TYPE_BY_ROLE) as $code) {
            $user = $this->signIn($code);
            $expected = in_array($code, Order::RAISER_ROLES, true) ? $code : null;
            foreach ([RequisitionRaiser::ITEM, RequisitionRaiser::SERVICE] as $kind) {
                $this->assertSame($expected, app(RequisitionRaiser::class)->sideOfUser($user, $kind), $code);
            }
        }
        // Not even when a stored row says so.
        $master = RoleDefinition::where('code', 'master')->firstOrFail();
        $master->update(['permissions' => [...$master->permissions, ...self::ALL, 'raise.deck']]);
        $this->signIn('master');
        $this->get('/requisition/create')->assertRedirect('/home');
        $this->role([...self::ALL, 'raise.deck'], 'srd');
        $this->assertNull(app(RequisitionRaiser::class)->sideOfRole('custom-bosun', RequisitionRaiser::ITEM));
    }

    public function test_a_role_without_exactly_one_side_cannot_raise(): void
    {
        foreach ([[], ['raise.deck', 'raise.engine']] as $sides) {
            $this->role([...self::ALL, ...$sides]);
            $this->signIn('custom-bosun');
            $this->get('/requisition/create')->assertRedirect('/home');
            $this->get('/service-requisition/create')->assertRedirect('/home');
        }
    }

    public function test_another_vessels_draft_cannot_be_submitted(): void
    {
        $this->role([...self::ALL, 'raise.deck']);
        $order = $this->makeOrder(['status' => 'draft', 'ord_status' => false]);
        $this->signIn('custom-bosun', $this->makeVessel('MT OTHER')->id);
        $this->post("/requisition/{$order->id}/submit")->assertForbidden();
    }

    public function test_the_master_confirms_receipt_when_the_role_no_longer_can(): void
    {
        $role = $this->role([...self::ALL, 'raise.engine']);
        $user = $this->signIn('custom-bosun');
        $order = $this->submitAs($user);
        $this->assertSame('custom-bosun', $order->receiptConfirmerRole());

        DB::table('roles')->where('role', 'custom-bosun')->update(['status' => false]);
        $this->assertSame('master', $order->receiptConfirmerRole(), 'nobody left with the role');
        DB::table('roles')->where('role', 'custom-bosun')->update(['status' => true]);
        $this->role(['requisitions.view']);
        $this->assertSame('master', $order->receiptConfirmerRole(), 'the permission was taken away');
        $this->role([...self::ALL, 'raise.engine'])->update(['is_active' => false]);
        request()->attributes->remove(Access::class);
        $this->assertSame('master', $order->receiptConfirmerRole(), 'the role is switched off');

        // Changing the side later does not move what was already raised.
        $this->role([...self::ALL, 'raise.deck']);
        $this->signIn('chief-engineer');
        $this->get('/pending/requisition')->assertOk()->assertSee($order->req_no);
    }

    public function test_a_rejection_by_the_role_is_a_ship_rejection(): void
    {
        $this->role([...self::ALL, 'raise.deck']);
        $order = $this->makeOrder(['status' => 'rejected', 'ord_status' => true, 'req_no' => 'SHIP-REJECTED', 'rejected_by_role' => 'custom-bosun']);
        $this->signIn('gm-srd');
        $this->get('/rejected/requisition')->assertOk()->assertDontSee($order->req_no);
        $this->get('/order/detail/'.$order->id)->assertOk()->assertSee('Bosun & Crew')->assertDontSee('custom bosun');
    }

    public function test_the_roles_page_asks_for_a_side_and_offers_it_only_to_new_ship_roles(): void
    {
        $role = $this->role(['requisitions.view']);
        $this->signIn('super-admin');
        $url = '/home/roles/'.$role->id;
        $this->get($url)->assertOk()->assertSee('value="requisitions.raise" data', false)->assertSee('name="raise_side"', false);

        $this->post($url.'/update', ['name' => 'Bosun', 'permissions' => ['requisitions.raise']])->assertSessionHasErrors('raise_side');
        $this->assertSame(['requisitions.view'], $role->fresh()->permissions);
        $this->post($url.'/update', ['name' => 'Bosun', 'permissions' => ['requisitions.raise'], 'raise_side' => 'raise.other'])->assertSessionHasErrors('raise_side');
        $this->post($url.'/update', ['name' => 'Bosun', 'permissions' => ['requisitions.raise'], 'raise_side' => 'raise.engine'])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['requisitions.view', 'requisitions.raise', 'raise.engine'], $role->fresh()->permissions);
        $this->get($url)->assertOk()->assertSee('Raises for Engine');
        $this->get('/home/roles')->assertOk();

        $this->post($url.'/update', ['name' => 'Bosun', 'permissions' => ['requisitions.view'], 'raise_side' => 'raise.engine'])->assertSessionHasNoErrors();
        $this->assertSame(['requisitions.view'], $role->fresh()->permissions, 'a side alone means nothing');

        foreach (['master', 'chief-officer', 'gm-srd'] as $code) {
            $builtIn = RoleDefinition::where('code', $code)->firstOrFail();
            $this->get('/home/roles/'.$builtIn->id)->assertOk()->assertDontSee('value="requisitions.raise" data', false)->assertDontSee('<input type="radio" name="raise_side"', false);
            $this->post("/home/roles/{$builtIn->id}/update", ['name' => $builtIn->name, 'permissions' => ['requisitions.raise'], 'raise_side' => 'raise.deck'])->assertSessionHasErrors('permissions.0');
        }
        $this->assertNotContains('requisitions.raise', PermissionCatalog::keysFor('srd', true));
    }
}
