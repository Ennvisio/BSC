<?php

namespace Tests\Feature\Sync\Bootstrap;

use App\Sync\Bootstrap\VesselExporter;
use App\Sync\Bootstrap\VesselImporter;
use App\Sync\Bootstrap\VesselPackage;
use App\Sync\SyncContext;
use App\Sync\SyncNodes;
use App\Sync\TriggerManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use ZipArchive;

/**
 * The export on real MySQL with the real capture triggers: the consistent
 * snapshot, the scope sub-queries (users by their role's vessel) and paging
 * by id. Opt-in like MySqlCaptureTest: set SYNC_MYSQL_TEST_DATABASE (a
 * database whose name ends in "_test" on this machine).
 */
class VesselExportMySqlTest extends TestCase
{
    private const CONNECTION = 'mysql_bootstrap_test';

    private const VESSEL = 'mysql_bootstrap_vessel_test';

    protected function setUp(): void
    {
        parent::setUp();

        $database = (string) env('SYNC_MYSQL_TEST_DATABASE', '');
        $host = (string) env('SYNC_MYSQL_TEST_HOST', '127.0.0.1');
        if ($database === '') {
            $this->markTestSkipped('Set SYNC_MYSQL_TEST_DATABASE to run the MySQL vessel export test.');
        }
        if (! str_ends_with($database, '_test') || ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            $this->fail('Refusing to rebuild a database whose name does not end in "_test" or that is not on this machine.');
        }

        config([
            'database.connections.'.self::CONNECTION => [
                'driver' => 'mysql', 'host' => $host, 'port' => env('SYNC_MYSQL_TEST_PORT', '3306'),
                'database' => $database, 'username' => env('SYNC_MYSQL_TEST_USERNAME', 'root'),
                'password' => env('SYNC_MYSQL_TEST_PASSWORD', ''), 'unix_socket' => '',
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
                'prefix_indexes' => true, 'strict' => true, 'engine' => null,
            ],
            'database.default' => self::CONNECTION,
            'navisuite.mode' => 'cloud',
            'sync.enabled_tables' => 'currencies,ranks,categories,@master,@inventory,@pms,@requisitions,@attachments',
        ]);
        DB::purge(self::CONNECTION);
        Artisan::call('migrate:fresh', ['--database' => self::CONNECTION, '--force' => true]);
        app(TriggerManager::class)->install();
    }

    public function test_a_full_export_on_mysql(): void
    {
        $cloud = app(SyncNodes::class)->register('cloud', null, 'Cloud');
        config(['sync.node_id' => $cloud['node']->node_id]);

        foreach ([7 => 'MT ONE', 8 => 'MT TWO'] as $id => $name) {
            DB::table('vessels')->insert([
                'id' => $id, 'name' => $name, 'owner_name' => '-', 'owner_address' => '-', 'manager_name' => '-',
                'manager_address' => '-', 'master_name' => '-', 'master_cert_no' => '-', 'master_cert_validity' => '2030-01-01',
                'ch_eng_name' => '-', 'ch_eng_cert_no' => '-', 'ch_eng_cert_validity' => '2030-01-01', 'status' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $vesselNode = app(SyncNodes::class)->register('vessel', 7, 'MT ONE');

        $hash = Hash::make('crew-pass');
        foreach (['master@one.test' => 7, 'master@two.test' => 8, 'supt@office.test' => null] as $email => $vessel) {
            $user = DB::table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => $hash, 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('roles')->insert(['user_id' => $user, 'vessel_id' => $vessel, 'role' => $vessel ? 'master' : 'technical-superintendent',
                'user_type' => $vessel ? 'ship' : 'srd', 'created_by' => 'seed', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $category = (int) DB::table('categories')->value('id');
        $group = DB::table('item_groups')->insertGetId(['name' => 'G', 'path' => 'G', 'category_id' => $category, 'created_at' => now(), 'updated_at' => now()]);
        // More items than one page of the export's paging (2,000), with an
        // impa_code production holds and the old integer column refused.
        $items = [];
        for ($i = 1; $i <= 2500; $i++) {
            $items[] = ['category_id' => $category, 'item_group_id' => $group, 'impa_code' => '-', 'name' => "ITEM {$i}", 'unit' => 'PCS',
                'created_by' => '1', 'updated_by' => '1', 'status' => true, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($items, 500) as $chunk) {
            DB::table('items')->insert($chunk);
        }
        $firstItem = (int) DB::table('items')->min('id');
        DB::table('vessel_items')->insert([
            ['vessel_id' => 7, 'item_id' => $firstItem, 'stock_qty' => 4, 'created_at' => now(), 'updated_at' => now()],
            ['vessel_id' => 8, 'item_id' => $firstItem, 'stock_qty' => 9, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $path = sys_get_temp_dir().'/navisuite-mysql-'.bin2hex(random_bytes(4)).'.'.VesselPackage::EXTENSION;
        try {
            $result = app(VesselExporter::class)->export(7, $path);

            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $manifest = json_decode($zip->getFromName('manifest.json'), true);
            $key = VesselPackage::keyFromToken($vesselNode['token'], $manifest['package_id']);
            $this->assertSame(VesselPackage::mac($manifest, $key), $manifest['mac']);

            $read = function (string $table) use ($zip, $manifest, $key) {
                $rows = [];
                foreach ($manifest['tables'][$table]['parts'] as $part) {
                    foreach (explode("\n", trim(gzdecode(VesselPackage::decrypt($zip->getFromName($part['name']), $key, $part['name'])))) as $line) {
                        $rows[] = json_decode($line, true);
                    }
                }

                return $rows;
            };

            $this->assertCount(2500, $read('items'), 'the whole catalogue, across export pages');
            $this->assertSame(['-'], array_values(array_unique(array_column($read('items'), 'impa_code'))));
            $this->assertSame(['master@one.test', 'supt@office.test'], collect($read('users'))->pluck('email')->sort()->values()->all());
            $this->assertSame([7], array_map(fn ($r) => (int) $r['id'], $read('vessels')));
            $this->assertSame([4], array_map(fn ($r) => (int) $r['stock_qty'], $read('vessel_items')));
            $this->assertNotNull(DB::table('vessels')->where('id', 7)->value('offline_enabled_at'));
            $this->assertSame(0, DB::table('sync_outbox')->where('table_name', 'sync_row_bases')->count(), 'bookkeeping is not captured');
            $this->assertGreaterThan(0, $result['position']);
            $zip->close();

            // ---- And loaded into a fresh vessel server on MySQL: the real
            // migrations, with the lists they pre-fill, and the real triggers.
            $cloudCurrencies = DB::table('currencies')->orderBy('code')->pluck('sync_uuid', 'code')->all();
            $vesselDatabase = 'navisuite_vessel_test';
            DB::statement("CREATE DATABASE IF NOT EXISTS `{$vesselDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            config([
                'database.connections.'.self::VESSEL => ['database' => $vesselDatabase] + config('database.connections.'.self::CONNECTION),
                'database.default' => self::VESSEL,
                'navisuite.mode' => 'vessel', 'navisuite.vessel_id' => 7,
                'sync.node_id' => $vesselNode['node']->node_id, 'sync.node_token' => $vesselNode['token'],
            ]);
            DB::purge(self::VESSEL);
            Artisan::call('migrate:fresh', ['--database' => self::VESSEL, '--force' => true]);
            app(TriggerManager::class)->install();
            $this->assertGreaterThan(0, DB::table('currencies')->count(), 'the migrations pre-fill currencies, as on a real install');
            $this->assertNotEquals($cloudCurrencies, DB::table('currencies')->orderBy('code')->pluck('sync_uuid', 'code')->all(), 'with identities of their own');

            $loaded = app(VesselImporter::class)->import($path);

            $this->assertSame(1, $loaded['crew']);
            $this->assertSame(2500, DB::table('items')->count());
            $this->assertSame([7], DB::table('vessels')->pluck('id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame(4, (int) DB::table('vessel_items')->value('stock_qty'));
            $this->assertEquals($cloudCurrencies, DB::table('currencies')->orderBy('code')->pluck('sync_uuid', 'code')->all(), 'replaced by the cloud\'s');
            $this->assertTrue(Hash::check('crew-pass', DB::table('users')->where('email', 'master@one.test')->value('password')));
            $this->assertSame(0, DB::table('sync_outbox')->count(), 'loading sends nothing back');
            $this->assertSame(1, (int) DB::selectOne('SELECT @@FOREIGN_KEY_CHECKS AS v')->v, 'foreign keys are checked again');

            // Records made on board afterwards continue after the cloud's ids, and are captured.
            $highest = (int) DB::table('items')->max('id');
            $new = DB::table('items')->insertGetId(['category_id' => $category, 'item_group_id' => $group, 'impa_code' => '-', 'name' => 'NEW ON BOARD',
                'unit' => 'PCS', 'created_by' => '1', 'updated_by' => '1', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->assertGreaterThan($highest, $new);
            $this->assertSame(1, DB::table('sync_outbox')->where('table_name', 'items')->count());
        } finally {
            @unlink($path);
            SyncContext::withoutCapture(fn () => null);
        }
    }
}
