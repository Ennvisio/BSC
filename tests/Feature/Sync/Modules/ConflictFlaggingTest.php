<?php

namespace Tests\Feature\Sync\Modules;

use App\Sync\Models\SyncConflict;
use Illuminate\Support\Facades\DB;

/**
 * PD-59 A (option 2): on records both sides change, every conflict settled
 * automatically is flagged for a person, and a conflict is recognised from
 * the values both sides last agreed on, not from the clocks.
 */
class ConflictFlaggingTest extends BusinessSyncTestCase
{
    private function survey(): string
    {
        $this->onCloud(fn () => DB::table('surveys')->insert(['name' => 'ANNUAL', 'status' => true, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]));
        $this->assertCycleOk();
        $uuid = $this->onShip(function () {
            $id = DB::table('vessel_surveys')->insertGetId([
                'vessel_id' => 7, 'survey_id' => (int) DB::table('surveys')->where('name', 'ANNUAL')->value('id'), 'society_name' => 'DNV',
                'survey_date' => '2026-06-01', 'survey_exp_date' => '2027-06-01', 'status' => true,
                'created_by' => $this->userId('master@mvtest.test'), 'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00',
            ]);

            return $this->uuidFor('vessel_surveys', $id);
        });
        $this->assertCycleOk();

        return $uuid;
    }

    private function change(string $server, string $uuid, array $values): void
    {
        $this->on($server, fn () => DB::table('vessel_surveys')->where('sync_uuid', $uuid)->update($values));
    }

    private function conflicts(string $server, string $table): array
    {
        return $this->on($server, fn () => SyncConflict::query()->where('table_name', $table)->pluck('status')->all());
    }

    public function test_a_survey_changed_on_both_sides_is_settled_and_flagged_on_both(): void
    {
        $uuid = $this->survey();
        $this->change('ship', $uuid, ['survey_exp_date' => '2027-07-01', 'updated_at' => '2026-11-02 08:00:00']);
        $this->change('cloud', $uuid, ['survey_exp_date' => '2027-08-01', 'updated_at' => '2026-11-02 09:00:00']);

        $this->assertCycleOk();
        $this->assertCycleOk();

        foreach (['ship', 'cloud'] as $server) {
            $this->assertSame('2027-08-01', (string) $this->row($server, 'vessel_surveys', $uuid)->survey_exp_date, $server);
            $this->assertSame(['needs_review'], $this->conflicts($server, 'vessel_surveys'), $server);
        }
    }

    public function test_different_fields_changed_on_both_sides_are_both_kept_whatever_the_clocks_say(): void
    {
        $uuid = $this->survey();
        // The ship's clock is a year behind, the office's a year ahead.
        $this->change('ship', $uuid, ['society_name' => 'ABS', 'updated_at' => '2025-11-02 08:00:00']);
        $this->change('cloud', $uuid, ['survey_exp_date' => '2027-08-01', 'updated_at' => '2027-11-02 09:00:00']);

        $this->assertCycleOk();
        $this->assertCycleOk();

        foreach (['ship', 'cloud'] as $server) {
            $row = $this->row($server, 'vessel_surveys', $uuid);
            $this->assertSame(['ABS', '2027-08-01'], [$row->society_name, (string) $row->survey_exp_date], $server);
            $this->assertSame([], $this->conflicts($server, 'vessel_surveys'), "{$server}: nobody lost anything");
        }
    }

    public function test_a_conflict_is_recorded_once_when_the_answer_is_lost_and_the_batch_sent_again(): void
    {
        $uuid = $this->survey();
        $this->change('ship', $uuid, ['society_name' => 'ABS', 'updated_at' => '2026-11-02 08:00:00']);
        $this->change('cloud', $uuid, ['society_name' => 'BV', 'updated_at' => '2026-11-02 09:00:00']);
        $this->network = function (string $path) {
            static $dropped = false;
            if (! $dropped && str_ends_with($path, '/push')) {
                $dropped = true;

                return 'drop-response';
            }

            return 'up';
        };

        $this->assertFalse($this->syncCycle()['ok'], 'the answer was lost');
        $this->assertCycleOk();
        $this->assertCycleOk();

        $this->assertSame(['needs_review'], $this->conflicts('cloud', 'vessel_surveys'));
        $this->assertSame('BV', $this->row('ship', 'vessel_surveys', $uuid)->society_name);
    }

    public function test_a_requisition_line_status_changed_on_both_sides_is_flagged(): void
    {
        $orderId = $this->draftOnBoard(['ME-100' => 4]);
        $uuid = $this->submitOnBoard($orderId);
        $this->assertCycleOk();

        $this->onShip(fn () => DB::table('order_items')->where('order_id', $orderId)->update(['status' => 0, 'updated_at' => now()->addMinute()]));
        $this->onCloud(fn () => \App\Sync\WrongSideEdits::outsideTheApplication(fn () => DB::table('order_items')->where('order_id', $this->idOf('orders', $uuid))->update(['status' => 2, 'updated_at' => now()->addMinutes(2)])));
        $this->assertCycleOk();
        $this->assertCycleOk();

        $this->assertSame(['needs_review'], $this->conflicts('cloud', 'order_items'));
        $this->assertSame(0, (int) $this->onCloud(fn () => DB::table('order_items')->where('order_id', $this->idOf('orders', $uuid))->value('status')), 'the ship\'s value, as before');
    }
}
