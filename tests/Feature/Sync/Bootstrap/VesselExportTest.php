<?php

namespace Tests\Feature\Sync\Bootstrap;

use App\Sync\Bootstrap\VesselExporter;
use App\Sync\Bootstrap\VesselPackage;
use App\Sync\Engine\SyncServer;
use App\Sync\SensitiveValues;
use App\Sync\SyncCursors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\Feature\Sync\Modules\BusinessSyncTestCase;
use ZipArchive;

/**
 * The vessel data package (docs/vessel-bootstrap-design.md, section 5): one
 * vessel's data and the fleet-wide data, exactly as the cloud's pull would
 * choose it, plus the vessel's records that only travel up. Encrypted for
 * that vessel's node only.
 */
class VesselExportTest extends BusinessSyncTestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function export(int $vesselId = 7, bool $markOffline = true): array
    {
        $path = sys_get_temp_dir().'/navisuite-test-'.bin2hex(random_bytes(4)).'.'.VesselPackage::EXTENSION;
        $this->files[] = $path;

        return $this->onCloud(fn () => app(VesselExporter::class)->export($vesselId, $path, $markOffline));
    }

    /** Opens a package the way the vessel will: with its own token. @return array{manifest: array, rows: array<string, list<array>>} */
    private function open(string $path, string $token): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $key = VesselPackage::keyFromToken($token, $manifest['package_id']);
        if (! hash_equals(VesselPackage::mac($manifest, $key), (string) $manifest['mac'])) {
            throw new RuntimeException('The manifest does not match this vessel\'s key.');
        }

        $rows = [];
        foreach ([...$manifest['tables'], VesselPackage::BASES => $manifest['bases']] as $table => $entry) {
            $rows[$table] = [];
            foreach ($entry['parts'] as $part) {
                $blob = $zip->getFromName($part['name']);
                $this->assertSame($part['sha256'], hash('sha256', $blob), "{$part['name']} checksum");
                foreach (explode("\n", trim(gzdecode(VesselPackage::decrypt($blob, $key, $part['name'])))) as $line) {
                    if ($line !== '') {
                        $rows[$table][] = json_decode($line, true);
                    }
                }
            }
            if ($table !== VesselPackage::BASES) {
                $this->assertCount($entry['rows'], $rows[$table], "{$table}: the manifest counts what is inside");
            }
        }
        $zip->close();

        return ['manifest' => $manifest, 'rows' => $rows];
    }

    public function test_the_package_holds_this_vessels_data_and_the_fleet_wide_data_only(): void
    {
        $this->onCloud(function () {
            // MV OTHER's own records, which must not travel to MV TEST.
            DB::table('vessel_items')->insert(['vessel_id' => 8, 'item_id' => $this->itemId('ME-200'), 'stock_qty' => 3, 'created_at' => now(), 'updated_at' => now()]);
        });

        $result = $this->export();
        $package = $this->open($result['path'], $this->vesselToken);
        $rows = $package['rows'];

        $this->assertSame(7, $package['manifest']['vessel']['id']);
        $this->assertSame([7], array_map(fn ($r) => (int) $r['id'], $rows['vessels']), 'only its own vessel record, with its cloud id');
        $this->assertSame([7], array_values(array_unique(array_map(fn ($r) => (int) $r['vessel_id'], $rows['vessel_items']))), 'only its own catalogue links');
        $this->assertCount(2, $rows['items'], 'the whole catalogue');

        $emails = array_column($rows['users'], 'email');
        $this->assertContains('master@mvtest.test', $emails);
        $this->assertContains('tech.supt@office.test', $emails, 'office users, for names on records');
        $this->assertNotContains('master@mvother.test', $emails, 'never another vessel\'s crew');
        foreach ($rows['roles'] as $role) {
            $this->assertContains($role['vessel_id'] === null ? null : (int) $role['vessel_id'], [7, null]);
        }

        $byEmail = array_column($rows['users'], null, 'email');
        $this->assertTrue(Hash::check('secret', $byEmail['master@mvtest.test']['password']), 'the crew sign in with their own password');
        $this->assertFalse(Hash::check('secret', $byEmail['tech.supt@office.test']['password']), 'office users cannot sign in on board');
        $this->assertArrayNotHasKey('remember_token', $byEmail['master@mvtest.test'], 'local-only columns stay behind');

        foreach (['id', 'sync_uuid', 'sync_version'] as $column) {
            $this->assertArrayHasKey($column, $rows['vessel_items'][0], "{$column} is kept as on the cloud");
        }
        // Local columns sync never sends, but a new vessel starts from.
        $this->assertSame(10, (int) $rows['vessel_items'][0]['stock_qty'], 'the stock on board');
        foreach ($rows['items'] as $item) {
            $this->assertNotEmpty($item['item_key'], 'each item\'s key');
        }
        $this->assertSame([], $result['dangling']);
    }

    public function test_records_that_only_travel_up_are_included_for_this_vessel_only(): void
    {
        // History recorded on the cloud before the vessels had their own
        // server (the app refuses it now that MV TEST has one).
        $this->onCloud(fn () => \App\Sync\WrongSideEdits::outsideTheApplication(function () {
            foreach ([7, 8] as $vessel) {
                DB::table('stock_movements')->insert(['vessel_id' => $vessel, 'item_id' => $this->itemId('ME-100'), 'type' => 'received',
                    'qty' => 5, 'balance_after' => 5, 'moved_on' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()]);
            }
        }));

        $rows = $this->open($this->export()['path'], $this->vesselToken)['rows'];

        $this->assertSame([7], array_map(fn ($r) => (int) $r['vessel_id'], $rows['stock_movements']), 'its own stock history, which sync never sends down');
    }

    public function test_only_this_vessels_node_can_open_the_package(): void
    {
        $path = $this->export()['path'];

        $this->expectException(RuntimeException::class);
        $this->open($path, str_repeat('x', 64));
    }

    public function test_a_changed_manifest_is_noticed(): void
    {
        $path = $this->export()['path'];
        $zip = new ZipArchive();
        $zip->open($path);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $manifest['vessel']['id'] = 8;
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->close();

        $this->expectException(RuntimeException::class);
        $this->open($path, $this->vesselToken);
    }

    public function test_the_cloud_continues_this_vessel_from_the_export_position_with_bases_and_no_password_hash(): void
    {
        $result = $this->export();

        $this->onCloud(function () use ($result) {
            $this->assertSame($result['position'], app(SyncCursors::class)->position($this->vesselNode, SyncServer::STREAM_PULL));

            $bases = DB::table('sync_row_bases')->where('peer_node', strtolower($this->vesselNode))->where('table_name', 'users')->get();
            $this->assertNotEmpty($bases, 'users merge by column, so both sides start with a base');
            foreach ($bases as $base) {
                $values = json_decode($base->base_values, true);
                $this->assertTrue(SensitiveValues::isFingerprint($values['password']), 'a fingerprint, not the hash');
            }
        });
        $package = $this->open($result['path'], $this->vesselToken);
        $this->assertNotEmpty($package['rows'][VesselPackage::BASES], 'the vessel gets the same bases');
        foreach ($package['rows'][VesselPackage::BASES] as $base) {
            if ($base['t'] === 'users') {
                $this->assertTrue(SensitiveValues::isFingerprint($base['v']['password']));
            }
        }
    }

    public function test_exporting_marks_the_vessel_as_running_its_own_server(): void
    {
        $this->onCloud(fn () => DB::table('vessels')->where('id', 7)->update(['offline_enabled_at' => null]));

        $result = $this->export();

        $this->assertTrue($result['marked_offline']);
        $this->assertNotNull($this->onCloud(fn () => DB::table('vessels')->where('id', 7)->value('offline_enabled_at')));
        $this->assertNotNull($this->open($result['path'], $this->vesselToken)['rows']['vessels'][0]['offline_enabled_at'], 'the package already says so');
    }

    public function test_a_vessel_without_a_sync_node_is_refused_and_nothing_is_written(): void
    {
        $path = sys_get_temp_dir().'/navisuite-test-none.'.VesselPackage::EXTENSION;
        $this->files[] = $path;

        try {
            $this->onCloud(fn () => app(VesselExporter::class)->export(8, $path));
            $this->fail('exported a vessel without a node');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no active sync node', $e->getMessage());
        }
        $this->assertFileDoesNotExist($path);
        $this->assertNull($this->onCloud(fn () => DB::table('vessels')->where('id', 8)->value('offline_enabled_at')), 'not marked either');
    }

    public function test_the_command_asks_first_and_never_prints_the_token(): void
    {
        $this->onCloud(function () {
            $this->artisan('navisuite:vessel-export', ['vessel' => 7])
                ->expectsConfirmation('Continue?', 'no')
                ->expectsOutputToContain('Cancelled. Nothing was changed.')
                ->assertFailed();

            $output = sys_get_temp_dir().'/navisuite-test-cmd.'.VesselPackage::EXTENSION;
            $this->files[] = $output;
            $this->artisan('navisuite:vessel-export', ['vessel' => 7, '--force' => true, '--output' => $output])
                ->expectsOutputToContain('Vessel package ready')
                ->doesntExpectOutputToContain($this->vesselToken)
                ->assertSuccessful();
            $this->assertFileExists($output);
        });
    }
}
