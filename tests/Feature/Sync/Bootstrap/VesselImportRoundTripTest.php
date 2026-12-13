<?php

namespace Tests\Feature\Sync\Bootstrap;

use Illuminate\Database\Schema\Blueprint;
use App\Sync\Engine\RowCodec;
use App\PmsComponent;
use App\Sync\Bootstrap\VesselExporter;
use App\Sync\Bootstrap\VesselImporter;
use App\Sync\Bootstrap\VesselPackage;
use App\Sync\Bootstrap\VesselPackageDownloader;
use App\Sync\Engine\SyncAgent;
use App\Sync\Models\SyncConflict;
use App\Sync\SyncContext;
use App\Sync\SyncRegistry;
use App\Sync\SyncState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Feature\Sync\Modules\BusinessSyncTestCase;
use ZipArchive;

/**
 * Export on the cloud, load into a fresh vessel server, sync: no hand
 * fixes (docs/vessel-bootstrap-design.md, sections 6 and 8). The Windows
 * shakedown (Checkpoint 13) needed seven of them without this.
 */
class VesselImportRoundTripTest extends BusinessSyncTestCase
{
    private const BOOKKEEPING = ['sync_outbox', 'sync_inbox', 'sync_cursors', 'sync_row_bases', 'sync_state', 'sync_conflicts',
        'sync_files', 'sync_file_grants', 'sync_deletions', 'sync_batches', 'sync_aliases', 'sync_logs'];

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function export(): string
    {
        $path = sys_get_temp_dir().'/navisuite-rt-'.bin2hex(random_bytes(4)).'.'.VesselPackage::EXTENSION;
        $this->files[] = $path;
        $this->onCloud(fn () => app(VesselExporter::class)->export(7, $path));

        return $path;
    }

    /**
     * The ship as the installer leaves it: every table empty, except what
     * the migrations pre-fill, with identities of its own.
     */
    private function freshShip(): void
    {
        $this->onShip(fn () => SyncContext::withoutCapture(function () {
            DB::statement('PRAGMA foreign_keys = OFF');
            // Records that refer to others first (users named on requisitions are never deleted while named).
            foreach (array_reverse([...app(SyncRegistry::class)->tableNames(), ...VesselPackage::EXTRA_TABLES, ...self::BOOKKEEPING]) as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
            DB::table('currencies')->insert([
                ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'created_at' => now(), 'updated_at' => now()],
                ['code' => 'BDT', 'name' => 'Taka', 'symbol' => 'Tk', 'created_at' => now(), 'updated_at' => now()],
            ]);
            DB::table('categories')->insert(['name' => 'Spares', 'symbol' => 'SPR', 'created_by' => 'install', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('budget_groups')->insert(['name' => 'Maintenance', 'status' => true, 'created_by' => 'install', 'created_at' => now(), 'updated_at' => now()]);
            DB::statement('PRAGMA foreign_keys = ON');
        }));
    }

    private function import(string $path): array
    {
        return $this->onShip(fn () => app(VesselImporter::class)->import($path));
    }

    private function trouble(string $server): array
    {
        return $this->on($server, fn () => [
            'failed' => DB::table('sync_inbox')->whereIn('status', ['failed', 'deferred'])->count(),
            'conflicts' => SyncConflict::query()->count(),
        ]);
    }

    public function test_a_fresh_vessel_loads_its_package_and_then_syncs_normally(): void
    {
        $path = $this->export();
        $this->freshShip();

        $result = $this->import($path);

        $this->assertGreaterThan(0, $result['crew']);
        $this->onShip(function () {
            $this->assertSame([7], DB::table('vessels')->pluck('id')->map(fn ($id) => (int) $id)->all(), 'its own record, with its cloud id');
            $this->assertTrue(Hash::check('secret', DB::table('users')->where('email', 'master@mvtest.test')->value('password')), 'the crew sign in');
            $this->assertFalse(DB::table('users')->where('email', 'master@mvother.test')->exists());
            $this->assertSame(10, (int) DB::table('vessel_items')->where('vessel_id', 7)->value('stock_qty'), 'the stock on board');
            $this->assertSame(0, DB::table('sync_outbox')->count(), 'loading sends nothing back');
            $this->assertSame(VesselImporter::DONE, app(SyncState::class)->get(VesselImporter::STATE)['status']);
        });
        foreach (['currencies' => 'code', 'categories' => 'symbol', 'budget_groups' => 'name'] as $table => $key) {
            $cloud = $this->onCloud(fn () => DB::table($table)->pluck('sync_uuid', $key)->sort()->all());
            $this->assertSame($cloud, $this->onShip(fn () => DB::table($table)->pluck('sync_uuid', $key)->sort()->all()), "{$table}: the install's own copies are replaced by the cloud's");
        }

        // Life goes on: the office adds to the catalogue, the ship sets a minimum stock.
        $this->onCloud(fn () => $this->addItem('ME-300', 'EXHAUST VALVE'));
        $this->onShip(fn () => DB::table('vessel_items')->where('vessel_id', 7)->update(['min_qty' => 3, 'updated_at' => now()]));
        $this->assertCycleOk();
        $this->assertCycleOk();

        $this->assertTrue($this->onShip(fn () => DB::table('items')->where('article_number', 'ME-300')->exists()), 'the office\'s new item arrives');
        $this->assertSame(3, (int) $this->onCloud(fn () => DB::table('vessel_items')->where('vessel_id', 7)->value('min_qty')), 'the ship\'s change reaches the office');
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('ship'));
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('cloud'));
    }

    public function test_the_roles_made_in_the_office_come_with_the_package(): void
    {
        $this->onCloud(function () {
            \App\RoleDefinition::create(['code' => 'custom-third-officer', 'name' => 'Third Officer', 'department' => 'ship', 'is_builtin' => false, 'is_active' => true, 'permissions' => ['certificates.view']]);
            $id = DB::table('users')->insertGetId(['name' => '3O', 'email' => '3o@mvtest.test', 'password' => Hash::make('secret'), 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('roles')->insert(['user_id' => $id, 'vessel_id' => 7, 'role' => 'custom-third-officer', 'user_type' => 'ship', 'created_by' => 'seed', 'status' => true, 'created_at' => now(), 'updated_at' => now()]);
        });
        $path = $this->export();
        $this->freshShip();
        $this->onShip(fn () => SyncContext::withoutCapture(fn () => \App\RoleDefinition::installBuiltIns()));

        $result = $this->import($path);

        $this->assertSame(18, $result['tables']['role_definitions']);
        $this->assertSame($this->onCloud(fn () => DB::table('roles')->where('vessel_id', 7)->count()), $result['crew'], 'crew with a new role are counted');
        $roles = fn () => DB::table('role_definitions')->orderBy('code')->pluck('permissions', 'code')->all();
        $this->assertSame($this->onCloud($roles), $this->onShip($roles));
        $this->assertCycleOk();
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('ship'));
    }

    public function test_changes_delivered_again_after_loading_find_nothing_to_change(): void
    {
        $path = $this->export();
        $this->freshShip();
        $this->import($path);
        $before = $this->onShip(fn () => DB::table('items')->count());

        // As if every cloud change made before or during the export arrived
        // again (the export's position is taken first, so some always may).
        $this->onShip(fn () => DB::table('sync_cursors')->where('stream', SyncAgent::STREAM_PULL)->update(['position' => 0]));
        $this->assertCycleOk();
        $this->assertCycleOk();

        $this->assertSame($before, $this->onShip(fn () => DB::table('items')->count()));
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('ship'));
    }

    public function test_files_named_by_the_records_are_fetched_after_loading(): void
    {
        $this->onCloud(fn () => DB::table('users')->where('email', 'master@mvtest.test')->update(['photo' => 'images/userphoto/missing-on-ship.jpg']));
        $path = $this->export();
        $this->freshShip();

        $result = $this->import($path);

        $this->assertGreaterThan(0, $result['files_wanted']);
        $uuid = $this->onShip(fn () => DB::table('users')->where('email', 'master@mvtest.test')->value('sync_uuid'));
        $this->assertSame('wanted', $this->onShip(fn () => DB::table('sync_files')->where(['table_name' => 'users', 'row_uuid' => $uuid, 'column_name' => 'photo'])->value('state')));
        $this->assertTrue($this->onCloud(fn () => DB::table('sync_file_grants')->where(['vessel_id' => 7, 'table_name' => 'users', 'row_uuid' => $uuid])->exists()), 'the cloud lets this vessel download it');
    }

    public function test_a_server_that_already_holds_data_is_refused_and_nothing_changes(): void
    {
        $path = $this->export();
        $items = $this->onShip(fn () => DB::table('items')->count());

        try {
            $this->import($path);
            $this->fail('loaded over existing data');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already holds data', $e->getMessage());
        }
        $this->assertSame($items, $this->onShip(fn () => DB::table('items')->count()));
        $this->assertNull($this->onShip(fn () => app(SyncState::class)->get(VesselImporter::STATE)), 'sync is not paused');
    }

    public function test_a_package_for_another_vessel_or_node_is_refused(): void
    {
        $path = $this->export();
        $this->freshShip();

        foreach ([
            'vessel 7, but this server is vessel 8' => ['navisuite.vessel_id' => 8],
            'not for this server' => ['sync.node_token' => str_repeat('z', 64)],
        ] as $message => $config) {
            try {
                $this->onShip(function () use ($path, $config) {
                    config($config);
                    app(VesselImporter::class)->import($path);
                });
                $this->fail("loaded: {$message}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->assertSame(2, $this->onShip(fn () => DB::table('currencies')->count()), 'nothing changed');
    }

    public function test_a_record_of_a_migration_no_release_holds_does_not_stop_the_load(): void
    {
        // Seen on the test cloud, whose database is a copy of an older one.
        $this->onCloud(fn () => DB::table('migrations')->insert(['migration' => '2026_10_03_100000_backfill_blank_user_types_on_roles_table', 'batch' => 1]));
        $path = $this->export();
        $this->freshShip();

        $this->import($path);

        $this->assertGreaterThan(2, $this->onShip(fn () => DB::table('currencies')->count()), 'the office\'s data arrived');
    }

    public function test_a_column_the_ship_calculates_itself_is_not_written_even_if_the_cloud_stores_it(): void
    {
        // Seen on the test cloud: pms_components.unique_scope is an ordinary
        // column there, so its values are in the package.
        $this->onCloud(function () {
            Schema::table('pms_components', function (Blueprint $t) {
                $t->dropUnique('pms_components_unique_name');
                $t->dropColumn('unique_scope');
            });
            Schema::table('pms_components', fn (Blueprint $t) => $t->string('unique_scope', 191)->nullable());
            app(RowCodec::class)->forgetColumns();
            \App\Sync\WrongSideEdits::outsideTheApplication(fn () => PmsComponent::create([
                'vessel_id' => 7, 'location_id' => DB::table('pms_locations')->value('id'), 'name' => 'AUTOPILOT',
                'category_id' => DB::table('pms_component_categories')->value('id'),
                'condition_id' => DB::table('pms_conditions')->where('is_default', true)->value('id'),
            ]));
        });
        $path = $this->export();
        $this->freshShip();
        $this->onShip(fn () => app(RowCodec::class)->forgetColumns());

        $this->import($path);

        $this->assertSame('root', $this->onShip(fn () => DB::table('pms_components')->where('name', 'AUTOPILOT')->value('unique_scope')), 'calculated on board');
    }

    public function test_a_server_on_another_release_is_refused(): void
    {
        $path = $this->export();
        $this->freshShip();
        $this->onShip(fn () => DB::table('migrations')->insert(['migration' => '2099_01_01_000000_only_on_this_server', 'batch' => 99]));

        try {
            $this->import($path);
            $this->fail('loaded into another release');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not on the same release', $e->getMessage());
            $this->assertStringContainsString('only_on_this_server', $e->getMessage());
        }
        $this->assertSame(2, $this->onShip(fn () => DB::table('currencies')->count()), 'nothing changed');
    }

    /** An export where the download looks for it (the default folder). */
    private function exportForDownload(): string
    {
        $path = VesselPackage::exportDirectory().'/test-'.bin2hex(random_bytes(4)).'.'.VesselPackage::EXTENSION;
        $this->files[] = $path;
        $this->onCloud(fn () => app(VesselExporter::class)->export(7, $path));

        return $path;
    }

    private function downloader(int $pieceBytes = 1024): VesselPackageDownloader
    {
        $downloader = new VesselPackageDownloader();
        $downloader->pieceBytes = $pieceBytes;

        return $downloader;
    }

    private function cleanDownloads(): void
    {
        foreach (glob(VesselPackageDownloader::directory().'/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function test_a_fresh_vessel_downloads_its_package_in_pieces_and_loads_it(): void
    {
        $this->cleanDownloads();
        $exported = $this->exportForDownload();
        $this->freshShip();

        $path = $this->onShip(fn () => $this->downloader()->download());
        $this->files[] = $path;

        $this->assertSame(hash_file('sha256', $exported), hash_file('sha256', $path), 'the same file, byte for byte');
        $this->assertGreaterThan(1, count(array_filter($this->requests, fn ($r) => str_ends_with($r['path'], '/bootstrap'))), 'in several pieces');
        $this->assertGreaterThan(0, $this->import($path)['crew']);
        $this->assertCycleOk();
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('ship'));
    }

    public function test_an_interrupted_download_continues_where_it_stopped(): void
    {
        $this->cleanDownloads();
        $exported = $this->exportForDownload();
        $pieces = (int) ceil(filesize($exported) / 1024);
        $this->assertGreaterThan(3, $pieces);

        // The link drops on the third piece.
        $this->network = fn (string $path, int $n) => str_ends_with($path, '/bootstrap') && $n === 3 ? 'down' : 'up';
        try {
            $this->onShip(fn () => $this->downloader()->download());
            $this->fail('the download survived a dropped link');
        } catch (\App\Sync\Engine\SyncTransportException) {
        }
        $this->network = 'up';
        $this->requests = [];

        $path = $this->onShip(fn () => $this->downloader()->download());
        $this->files[] = $path;

        $this->assertSame(hash_file('sha256', $exported), hash_file('sha256', $path));
        $this->assertSame($pieces - 2, count(array_filter($this->requests, fn ($r) => str_ends_with($r['path'], '/bootstrap'))), 'only the pieces still missing');
    }

    public function test_the_download_says_when_nothing_has_been_exported_yet(): void
    {
        $this->cleanDownloads();
        foreach (glob(VesselPackage::exportDirectory().'/*.'.VesselPackage::EXTENSION) ?: [] as $old) {
            @unlink($old);
        }

        try {
            $this->onShip(fn () => $this->downloader()->download());
            $this->fail('downloaded nothing');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('navisuite:vessel-export 7', $e->getMessage());
        }
        $this->assertSame([], glob(VesselPackageDownloader::directory().'/*') ?: [], 'nothing left behind');
        $this->assertNull(VesselPackage::latestFor('00000000-0000-4000-8000-000000000000'), 'another node finds no package of this vessel');
    }

    public function test_the_installers_first_load_keeps_sync_paused_until_the_data_is_loaded(): void
    {
        $this->cleanDownloads();
        foreach (glob(VesselPackage::exportDirectory().'/*.'.VesselPackage::EXTENSION) ?: [] as $old) {
            @unlink($old);
        }
        $this->freshShip();

        // Installed before the office exported anything: the load fails...
        $this->onShip(function () {
            $this->artisan('navisuite:vessel-import', ['--download' => true, '--first-install' => true, '--force' => true])
                ->expectsOutputToContain('Sync is paused until the vessel data is loaded.')
                ->expectsOutputToContain('navisuite:vessel-export 7')
                ->assertFailed();
        });
        // ...and the empty server does not start syncing on its own.
        $this->assertArrayHasKey('skipped', $this->onShip(fn () => app(SyncAgent::class)->cycle()));
        $this->assertSame(0, $this->onShip(fn () => DB::table('sync_inbox')->count()));

        // The office exports; running the same command again loads it.
        $this->exportForDownload();
        $this->onShip(function () {
            $this->artisan('navisuite:vessel-import', ['--download' => true, '--first-install' => true, '--force' => true])
                ->expectsOutputToContain('Loaded')
                ->assertSuccessful();
        });
        $this->cleanDownloads();
        $this->assertCycleOk();
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('ship'));
    }

    public function test_the_first_load_option_never_pauses_sync_on_a_server_with_data(): void
    {
        $this->assertFalse($this->onShip(fn () => app(VesselImporter::class)->holdSyncForFirstLoad()));
        $this->assertNull($this->onShip(fn () => app(SyncState::class)->get(VesselImporter::STATE)));
        $this->assertCycleOk();
    }

    public function test_a_load_that_stopped_after_the_requisitions_can_be_run_again(): void
    {
        // A requisition signed by crew, so the users are named on it.
        $orderId = $this->draftOnBoard(['ME-100' => 4]);
        $this->submitOnBoard($orderId);
        $this->assertCycleOk();
        $path = $this->export();
        $broken = $path.'.broken';
        $this->files[] = $broken;
        copy($path, $broken);
        $zip = new ZipArchive();
        $zip->open($broken);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $zip->addFromString($manifest['bases']['parts'][0]['name'], 'damaged'); // read after every table is loaded
        $zip->close();
        $this->freshShip();

        try {
            $this->import($broken);
            $this->fail('a damaged package loaded');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('run the import again', $e->getMessage());
        }
        $this->assertGreaterThan(0, $this->onShip(fn () => DB::table('orders')->count()), 'the requisitions were loaded before it stopped');

        $result = $this->import($path);

        $this->assertGreaterThan(0, $result['rows']);
        $this->assertSame(VesselImporter::DONE, $this->onShip(fn () => app(SyncState::class)->get(VesselImporter::STATE)['status']));
        $this->assertSame(1, $this->onShip(fn () => DB::table('orders')->count()), 'the requisition is there once');
        $this->assertTrue($this->onShip(fn () => DB::table('users')->where('email', 'co@mvtest.test')->exists()), 'and the officer who raised it');
    }

    public function test_a_load_that_stops_pauses_sync_until_it_is_run_again(): void
    {
        $path = $this->export();
        $broken = $path.'.broken';
        $this->files[] = $broken;
        copy($path, $broken);
        $zip = new ZipArchive();
        $zip->open($broken);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $zip->addFromString($manifest['bases']['parts'][0]['name'], 'damaged'); // read after the tables are loaded
        $zip->close();
        $this->freshShip();

        try {
            $this->import($broken);
            $this->fail('a damaged package loaded');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('run the import again', $e->getMessage());
        }
        $this->assertSame(VesselImporter::IN_PROGRESS, $this->onShip(fn () => app(SyncState::class)->get(VesselImporter::STATE)['status']));
        $this->assertArrayHasKey('skipped', $this->onShip(fn () => app(SyncAgent::class)->cycle()), 'nothing syncs from a half-loaded server');

        $result = $this->import($path);

        $this->assertGreaterThan(0, $result['rows']);
        $this->assertSame(VesselImporter::DONE, $this->onShip(fn () => app(SyncState::class)->get(VesselImporter::STATE)['status']));
        $this->assertCycleOk();
        $this->assertSame(['failed' => 0, 'conflicts' => 0], $this->trouble('ship'));
    }
}
