<?php

namespace Tests\Feature\Inventory;

use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * /home/item used to load every catalogue item into one page (hundreds of
 * thousands), which did not finish loading. It is now paged and searched
 * on the server, like the requisition lists.
 */
class ItemListPagingTest extends TestCase
{
    private const MYSQL_ONLY = [
        '2026_09_23_110100_add_title_and_category_to_vessel_certificates_table.php',
        '2026_09_23_120000_make_issue_auth_nullable_on_vessel_certificates.php',
        '2026_11_15_100000_add_performance_indexes.php',
    ];

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['navisuite.mode' => 'cloud', 'navisuite.vessel_id' => null, 'navisuite.support_accounts' => '']);

        foreach (glob(database_path('migrations/*.php')) as $file) {
            $name = basename($file);
            if (str_contains($name, '_sync_') || in_array($name, self::MYSQL_ONLY, true)) {
                continue;
            }
            Artisan::call('migrate', ['--path' => [$file], '--realpath' => true, '--force' => true]);
        }

        $this->admin = DB::table('users')->insertGetId([
            'name' => 'Admin', 'email' => 'admin@test.test', 'password' => Hash::make('secret'), 'status' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'user_id' => $this->admin, 'vessel_id' => null, 'role' => 'super-admin', 'user_type' => \App\Role::TYPE_BY_ROLE['super-admin'],
            'created_by' => 'seed', 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $spares = DB::table('categories')->insertGetId(['name' => 'Test Spares', 'symbol' => 'TSPR', 'created_by' => 'seed', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
        $paint = DB::table('categories')->insertGetId(['name' => 'Test Paintwork', 'symbol' => 'TPNT', 'created_by' => 'seed', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);

        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $rows[] = [
                'category_id' => $spares, 'impa_code' => 1000 + $i, 'name' => sprintf('Gasket %02d', $i), 'unit' => 'PC',
                'article_number' => "G-{$i}", 'item_key' => "g-{$i}", 'created_by' => 'seed', 'status' => true,
                'created_at' => now()->subMinutes(100 - $i), 'updated_at' => now(),
            ];
        }
        $rows[] = ['category_id' => $paint, 'impa_code' => 2001, 'name' => 'Primer red', 'unit' => 'LTR', 'article_number' => 'P-1',
            'item_key' => 'p-1', 'created_by' => 'seed', 'status' => true, 'created_at' => now()->subDay(), 'updated_at' => now()];
        $rows[] = ['category_id' => $paint, 'impa_code' => 2002, 'name' => 'Removed gasket', 'unit' => 'PC', 'article_number' => 'X-1',
            'item_key' => 'x-1', 'created_by' => 'seed', 'status' => false, 'created_at' => now(), 'updated_at' => now()];
        DB::table('items')->insert($rows);

        // Vessel 7 holds Gasket 05 and Primer red; vessel 8 holds Gasket 10.
        foreach ([7 => 'MV SEVEN', 8 => 'MV EIGHT'] as $id => $name) {
            DB::table('vessels')->insert([
                'id' => $id, 'name' => $name, 'owner_name' => '-', 'owner_address' => '-', 'manager_name' => '-',
                'manager_address' => '-', 'master_name' => '-', 'master_cert_no' => '-', 'master_cert_validity' => '2030-01-01',
                'ch_eng_name' => '-', 'ch_eng_cert_no' => '-', 'ch_eng_cert_validity' => '2030-01-01', 'status' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $id = fn (string $name) => DB::table('items')->where('name', $name)->value('id');
        DB::table('vessel_items')->insert([
            ['vessel_id' => 7, 'item_id' => $id('Gasket 05'), 'created_at' => now(), 'updated_at' => now()],
            ['vessel_id' => 7, 'item_id' => $id('Primer red'), 'created_at' => now(), 'updated_at' => now()],
            ['vessel_id' => 8, 'item_id' => $id('Gasket 10'), 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function shipUser(int $vessel): User
    {
        $user = DB::table('users')->insertGetId([
            'name' => 'Master', 'email' => "master{$vessel}@test.test", 'password' => Hash::make('secret'), 'status' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'user_id' => $user, 'vessel_id' => $vessel, 'role' => 'master', 'user_type' => \App\Role::TYPE_BY_ROLE['master'],
            'created_by' => 'seed', 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::findOrFail($user);
    }

    public function test_the_vessel_filter_shows_only_that_vessels_stock(): void
    {
        $response = $this->actAsAdmin()->get('/home/item?ship_id=7')->assertOk();
        $names = collect($response->viewData('items')->items())->pluck('name')->sort()->values()->all();
        $this->assertSame(['Gasket 05', 'Primer red'], $names);
    }

    public function test_the_category_filter_and_vessel_filter_combine_with_search(): void
    {
        $response = $this->actAsAdmin()->get('/home/item?cat_id='.DB::table('categories')->where('symbol', 'TPNT')->value('id'))->assertOk();
        $this->assertSame(['Primer red'], collect($response->viewData('items')->items())->pluck('name')->all());

        $response = $this->actAsAdmin()->get('/home/item?ship_id=7&q=gasket')->assertOk();
        $this->assertSame(['Gasket 05'], collect($response->viewData('items')->items())->pluck('name')->all());
        // The text search and page size keep the filters.
        $response->assertSee('name="ship_id" value="7"', false);
    }

    public function test_a_ship_user_is_offered_only_their_own_vessel(): void
    {
        $response = $this->actingAs($this->shipUser(7))->get('/home/item?ship_id=8')->assertOk();

        $response->assertSee('MV SEVEN')->assertDontSee('MV EIGHT');
        // Another vessel's id is ignored: the whole catalogue, not vessel 8's stock.
        $this->assertSame(0, $response->viewData('ship_id'));
        $this->assertSame(41, $response->viewData('items')->total());
    }

    private function actAsAdmin(): static
    {
        return $this->actingAs(User::findOrFail($this->admin));
    }

    public function test_the_list_shows_one_page_newest_first(): void
    {
        $response = $this->actAsAdmin()->get('/home/item')->assertOk();

        $response->assertSee('data-server-paginated', false)
            ->assertSee('Gasket 40')
            ->assertDontSee('Gasket 25')
            ->assertDontSee('Removed gasket')
            ->assertSee('of <strong>41</strong> items', false);
        $this->assertCount(15, $response->viewData('items')->items());
    }

    public function test_the_next_page_continues_the_serial_numbers(): void
    {
        $this->actAsAdmin()->get('/home/item?page=2')->assertOk()
            ->assertSee('Gasket 25')
            ->assertSee('<b class="serial"> 16</b>', false);
    }

    public function test_search_matches_across_all_pages(): void
    {
        $this->actAsAdmin()->get('/home/item?q=primer')->assertOk()
            ->assertSee('Primer red')
            ->assertDontSee('Gasket 40')
            ->assertSee('of <strong>1</strong> items', false);

        $this->actAsAdmin()->get('/home/item?q=paintwork')->assertOk()->assertSee('Primer red');
        $this->actAsAdmin()->get('/home/item?q=1003')->assertOk()->assertSee('Gasket 03');
    }

    public function test_page_size_can_be_chosen(): void
    {
        $response = $this->actAsAdmin()->get('/home/item?per_page=all')->assertOk();
        $this->assertCount(41, $response->viewData('items')->items());

        $response = $this->actAsAdmin()->get('/home/item?per_page=999')->assertOk();
        $this->assertCount(15, $response->viewData('items')->items());
    }
}
