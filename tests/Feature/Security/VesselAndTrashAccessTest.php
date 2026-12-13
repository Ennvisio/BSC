<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRequisitionSchema;
use Tests\TestCase;

/**
 * Owner's decision, 2026-12-13: super-admin and GM (SRD) add and edit vessels
 * and use the trash; only super-admin deactivates or deletes a vessel. These
 * actions used to check only that someone was signed in.
 */
class VesselAndTrashAccessTest extends TestCase
{
    use BuildsRequisitionSchema;

    /** Every role except super-admin and GM (SRD). */
    private const REFUSED = [
        'dgm-srd', 'agm-srd', 'am-srd', 'superintendent-srd', 'technical-superintendent', 'marine-superintendent',
        'dgm-ssm', 'agm-ssm', 'am-ssm', 'superintendent-ssm',
        'master', 'chief-engineer', 'chief-officer', 'second-engineer', 'operator',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['navisuite.mode' => 'cloud', 'navisuite.vessel_id' => null]);
        $this->buildRequisitionSchema();
        // The vessel list reads these too.
        foreach ([
            '2019_02_17_065914_create_boilers_table.php',
            '2019_02_17_070347_create_vessel_particulars_table.php',
            '2019_02_17_071117_create_dimensions_table.php',
            '2019_02_17_084024_create_engines_table.php',
            '2019_02_17_084318_create_framework_descriptions_table.php',
        ] as $migration) {
            Artisan::call('migrate', ['--path' => [database_path('migrations/'.$migration)], '--realpath' => true, '--force' => true]);
        }
    }

    private function as(string $role): static
    {
        $vessel = (\App\Role::TYPE_BY_ROLE[$role] ?? null) === 'ship' ? $this->vesselId : null;
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->makeUser($role, $vessel));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function editAddresses(): array
    {
        return [
            'add form' => ['GET', '/vessel/add'],
            'add' => ['POST', '/vessel/store/gen-info'],
            'detail form' => ['GET', '/vessel-detail-add/1'],
            'edit form' => ['GET', '/vessel-edit/1'],
            'general info' => ['POST', '/vessel/store/geninfo'],
            'particulars' => ['POST', '/vessel/store/particular-detail'],
            'framework' => ['POST', '/vessel/store/frame-work'],
            'dimension' => ['POST', '/vessel/store/dimension'],
            'engine' => ['POST', '/vessel/store/engine'],
            'boiler' => ['POST', '/vessel/store/boiler'],
            'trash' => ['GET', '/home/trash'],
            'restore' => ['POST', '/restore'],
            'permanent delete' => ['POST', '/permanent-delete'],
        ];
    }

    #[DataProvider('editAddresses')]
    public function test_other_roles_are_refused(string $method, string $address): void
    {
        foreach (self::REFUSED as $role) {
            $this->assertSame(403, $this->as($role)->json($method, $address)->status(), "{$role}: {$method} {$address}");
        }
    }

    #[DataProvider('editAddresses')]
    public function test_super_admin_and_gm_srd_pass_the_role_check(string $method, string $address): void
    {
        foreach (['super-admin', 'gm-srd'] as $role) {
            $this->actingAs($user = $this->makeUser($role));
            $request = \Illuminate\Http\Request::create($address, $method);
            $request->setUserResolver(fn () => $user);
            $route = app('router')->getRoutes()->match($request);
            $rule = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'));

            $this->assertNotNull($rule, "{$address} has no permission rule");
            $response = app(\App\Http\Middleware\RequirePermission::class)->handle($request, fn () => response('passed'), ...explode(',', substr($rule, 11)));
            $this->assertSame('passed', $response->getContent(), $role);
        }
    }

    public function test_only_super_admin_deactivates_or_deletes_a_vessel(): void
    {
        foreach (['gm-srd', ...self::REFUSED] as $role) {
            $this->as($role)->postJson('/vessel/toggle-status', ['id' => $this->vesselId, 'active' => 0])->assertForbidden();
            $this->as($role)->postJson('/vessel/delete', ['id' => $this->vesselId])->assertForbidden();
        }
        $this->assertTrue((bool) DB::table('vessels')->where('id', $this->vesselId)->value('status'));

        $this->as('super-admin')->postJson('/vessel/toggle-status', ['id' => $this->vesselId, 'active' => 0])->assertOk();
        $this->assertFalse((bool) DB::table('vessels')->where('id', $this->vesselId)->value('status'));
    }

    public function test_gm_srd_uses_the_trash_but_cannot_delete_a_vessel_from_it(): void
    {
        $category = $this->makeCategory('OLD');
        DB::table('categories')->where('id', $category->id)->update(['status' => false]);
        $this->as('gm-srd')->postJson('/restore', ['type' => 'category', 'id' => $category->id])->assertOk();
        $this->assertTrue((bool) DB::table('categories')->where('id', $category->id)->value('status'));

        DB::table('vessels')->where('id', $this->vesselId)->update(['status' => false]);
        $this->as('gm-srd')->get('/home/trash')->assertOk()
            ->assertSee('class="btn btn-info restore" data-id="'.$this->vesselId.'" data-type="vessel"', false)
            ->assertDontSee('permanent_delete" data-id="'.$this->vesselId.'"  data-type="vessel"', false);
        $this->as('super-admin')->get('/home/trash')->assertOk()
            ->assertSee('permanent_delete" data-id="'.$this->vesselId.'"  data-type="vessel"', false);

        $this->as('gm-srd')->postJson('/permanent-delete', ['type' => 'vessel', 'id' => $this->vesselId])->assertForbidden();
        $this->assertNotNull(DB::table('vessels')->find($this->vesselId));
    }

    public function test_the_vessel_list_offers_only_the_buttons_a_role_may_use(): void
    {
        $add = 'href="'.url('/vessel/add').'"';
        $edit = 'href="'.url('/vessel-edit/'.$this->vesselId).'"';
        $toggle = 'danger toggle-vessel-status"';

        $this->as('super-admin')->get('/home/vessel')->assertOk()->assertSee($add, false)->assertSee($edit, false)->assertSee($toggle, false);
        $this->as('gm-srd')->get('/home/vessel')->assertOk()->assertSee($add, false)->assertSee($edit, false)->assertDontSee($toggle, false);
        $this->as('am-ssm')->get('/home/vessel')->assertOk()->assertSee('MT TEST VESSEL')
            ->assertDontSee($add, false)->assertDontSee($edit, false)->assertDontSee($toggle, false);
    }

    public function test_a_guest_is_still_sent_to_the_login_page(): void
    {
        $this->get('/home/trash')->assertRedirect(route('login'));
        $this->get('/vessel/add')->assertRedirect(route('login'));
    }
}
