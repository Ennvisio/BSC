<?php

namespace Tests\Feature\Sync\Engine;

use App\Sync\Engine\RowCodec;
use App\Sync\Engine\SyncMaintenance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Modules\BusinessSyncTestCase;

/**
 * sync:retry works through a backlog in committed batches, with progress,
 * instead of one transaction for everything: in the Windows shakedown
 * (Checkpoint 13) 100,000 waiting changes in one transaction did not
 * finish on a 4 GB PC.
 */
class SyncRetryInBatchesTest extends BusinessSyncTestCase
{
    /**
     * Rows made on the cloud and stored on the ship as waiting changes, in
     * the order given, exactly as the cloud sends them.
     */
    private function waitingOnShip(array $tables): void
    {
        $events = $this->onCloud(function () use ($tables) {
            $events = [];
            foreach ($tables as [$table, $uuid]) {
                $encoded = app(RowCodec::class)->encodeCurrent($table, [$uuid])[$uuid];
                $events[] = ['table' => $table, 'uuid' => $uuid, 'version' => $encoded['version'], 'values' => $encoded['values']];
            }

            return $events;
        });
        $this->onShip(function () use ($events) {
            foreach ($events as $e) {
                DB::table('sync_inbox')->insert([
                    'event_id' => (string) Str::uuid(), 'source_node' => strtolower($this->cloudNode), 'table_name' => $e['table'],
                    'row_uuid' => $e['uuid'], 'operation' => 'insert', 'row_version' => $e['version'], 'vessel_id' => null,
                    'payload' => json_encode($e['values']), 'status' => 'deferred', 'attempts' => 1, 'received_at' => now(),
                ]);
            }
        });
    }

    private function newGroups(int $n, ?int $categoryId = null): array
    {
        return $this->onCloud(function () use ($n, $categoryId) {
            $categoryId ??= (int) DB::table('categories')->where('symbol', 'SPR')->value('id');
            $uuids = [];
            for ($i = 1; $i <= $n; $i++) {
                $id = DB::table('item_groups')->insertGetId(['name' => "BATCH GROUP {$i}", 'path' => "BATCH GROUP {$i}", 'category_id' => $categoryId, 'created_at' => now(), 'updated_at' => now()]);
                $uuids[] = ['item_groups', strtolower(DB::table('item_groups')->where('id', $id)->value('sync_uuid'))];
            }

            return $uuids;
        });
    }

    public function test_a_backlog_is_applied_in_batches_with_progress(): void
    {
        $this->waitingOnShip($this->newGroups(25));
        $messages = [];

        $results = $this->onShip(function () use (&$messages) {
            return app(SyncMaintenance::class)->retry(false, 10, function (string $m) use (&$messages) {
                $messages[] = $m;
            });
        });

        $this->assertSame(['applied' => 25, 'deferred' => 0, 'failed' => 0], $results[strtolower($this->cloudNode)]);
        $this->assertSame(25, $this->onShip(fn () => DB::table('item_groups')->where('name', 'like', 'BATCH GROUP %')->count()));
        $this->assertGreaterThanOrEqual(3, count($messages), 'progress after each batch');
        $this->assertSame('Applied 25 so far.', end($messages));
    }

    public function test_a_change_waiting_for_one_that_comes_later_is_applied_by_the_next_pass(): void
    {
        $category = $this->onCloud(fn () => DB::table('categories')->insertGetId(['name' => 'BATCH CATEGORY', 'symbol' => 'BTC', 'created_by' => 'office', 'status' => true, 'created_at' => now(), 'updated_at' => now()]));
        $categoryUuid = $this->onCloud(fn () => strtolower(DB::table('categories')->where('id', $category)->value('sync_uuid')));
        // The group (child) is stored before its category (parent).
        $this->waitingOnShip([...$this->newGroups(1, $category), ['categories', $categoryUuid]]);

        $results = $this->onShip(fn () => app(SyncMaintenance::class)->retry(false, 1));

        $this->assertSame(['applied' => 2, 'deferred' => 0, 'failed' => 0], $results[strtolower($this->cloudNode)]);
        $this->assertTrue($this->onShip(fn () => DB::table('item_groups')->where('name', 'BATCH GROUP 1')->exists()));
    }

    public function test_the_command_shows_progress_and_the_result(): void
    {
        $this->waitingOnShip($this->newGroups(3));

        $this->onShip(function () {
            $this->artisan('sync:retry')
                ->expectsOutputToContain('Applied 3 so far.')
                ->assertSuccessful();
        });
        $this->assertSame(0, $this->onShip(fn () => DB::table('sync_inbox')->where('status', 'deferred')->count()));
    }
}
