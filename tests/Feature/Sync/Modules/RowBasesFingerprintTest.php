<?php

namespace Tests\Feature\Sync\Modules;

use App\Sync\Models\SyncConflict;
use App\Sync\SensitiveValues;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * PD-37 item 2 (approved 2026-12-02): the row bases sync keeps to merge
 * users column by column hold a fingerprint of the password hash, never
 * the hash. Merging works as before: the side that alone changed the
 * password wins, without a conflict.
 */
class RowBasesFingerprintTest extends BusinessSyncTestCase
{
    private const EMAIL = 'master@mvtest.test';

    /** Every password hash the given server holds. */
    private function hashesOn(string $server): array
    {
        return $this->on($server, fn () => DB::table('users')->pluck('password')->filter()->values()->all());
    }

    /** Every stored base and offered value for users, on the given server. */
    private function userBasesOn(string $server): array
    {
        return $this->on($server, function () {
            $values = [];
            foreach (DB::table('sync_row_bases')->where('table_name', 'users')->get() as $row) {
                foreach ([$row->base_values, $row->offered_values] as $json) {
                    if ($json !== null) {
                        $values[] = json_decode($json, true);
                    }
                }
            }

            return $values;
        });
    }

    private function assertNoHashInBases(): void
    {
        foreach (['cloud', 'ship'] as $server) {
            $bases = $this->userBasesOn($server);
            $raw = json_encode($bases);
            foreach (array_unique([...$this->hashesOn('cloud'), ...$this->hashesOn('ship')]) as $hash) {
                $this->assertStringNotContainsString(substr(json_encode($hash), 1, -1), $raw, "{$server}: a password hash is kept in sync_row_bases");
            }
            foreach ($bases as $values) {
                if (array_key_exists('password', $values) && $values['password'] !== null) {
                    $this->assertTrue(SensitiveValues::isFingerprint($values['password']), "{$server}: the base keeps a fingerprint");
                }
            }
        }
    }

    public function test_bases_keep_a_fingerprint_of_the_password_not_the_hash(): void
    {
        // The office changes the master's record: it travels whole and both
        // sides now hold a base for it.
        $this->onCloud(fn () => DB::table('users')->where('email', self::EMAIL)->update(['name' => 'Master A', 'updated_at' => '2026-11-21 08:00:00']));
        $this->assertCycleOk();
        $this->assertCycleOk();

        $this->assertNotSame([], $this->userBasesOn('ship'), 'the ship keeps a base');
        $this->assertNoHashInBases();
    }

    public function test_a_password_changed_on_board_while_the_office_edits_the_user_merges_without_a_conflict(): void
    {
        // Bases first, as after a bootstrap or an earlier sync.
        $this->onCloud(fn () => DB::table('users')->where('email', self::EMAIL)->update(['name' => 'Master A', 'updated_at' => '2026-11-21 08:00:00']));
        $this->assertCycleOk();
        $this->assertCycleOk();
        $conflictsBefore = $this->onCloud(fn () => SyncConflict::query()->where('table_name', 'users')->count())
            + $this->onShip(fn () => SyncConflict::query()->where('table_name', 'users')->count());

        // Apart: the crew member changes their password on board; the office
        // renames them. The office's change is the newer one.
        $this->onShip(fn () => DB::table('users')->where('email', self::EMAIL)->update(['password' => Hash::make('ship-pass'), 'updated_at' => '2026-11-21 09:00:00']));
        $this->onCloud(fn () => DB::table('users')->where('email', self::EMAIL)->update(['name' => 'Master B', 'updated_at' => '2026-11-21 10:00:00']));

        $this->assertCycleOk();
        $this->assertCycleOk();

        foreach (['cloud', 'ship'] as $server) {
            $user = $this->on($server, fn () => DB::table('users')->where('email', self::EMAIL)->first());
            $this->assertTrue(Hash::check('ship-pass', $user->password), "{$server}: the password changed on board is kept, though the office's change is newer");
            $this->assertSame('Master B', $user->name, "{$server}: the office's rename is kept");
        }
        $conflictsAfter = $this->onCloud(fn () => SyncConflict::query()->where('table_name', 'users')->count())
            + $this->onShip(fn () => SyncConflict::query()->where('table_name', 'users')->count());
        $this->assertSame($conflictsBefore, $conflictsAfter, 'only one side changed the password: not a conflict');
        $this->assertNoHashInBases();
    }

    public function test_the_migration_converts_bases_already_stored_and_leaves_other_tables_alone(): void
    {
        $hash = Hash::make('old-secret');
        $this->onCloud(function () use ($hash) {
            DB::table('sync_row_bases')->insert([
                ['peer_node' => '11111111-1111-4111-8111-111111111111', 'table_name' => 'users', 'row_uuid' => '22222222-2222-4222-8222-222222222222',
                    'base_values' => json_encode(['name' => 'Old', 'password' => $hash]), 'offered_values' => json_encode(['name' => 'Old', 'password' => $hash, 'remember_token' => 'tok']),
                    'offered_seq' => 5, 'updated_at' => now()],
                ['peer_node' => '11111111-1111-4111-8111-111111111111', 'table_name' => 'orders', 'row_uuid' => '33333333-3333-4333-8333-333333333333',
                    'base_values' => json_encode(['remarks' => 'password']), 'offered_values' => null, 'offered_seq' => null, 'updated_at' => now()],
            ]);

            $migration = require database_path('migrations/2026_12_02_110000_fingerprint_sensitive_values_in_sync_row_bases.php');
            $migration->up();
            $migration->up(); // safe to run again

            $user = DB::table('sync_row_bases')->where('table_name', 'users')->first();
            $base = json_decode($user->base_values, true);
            $offered = json_decode($user->offered_values, true);
            $this->assertSame(SensitiveValues::fingerprintOf($hash), $base['password']);
            $this->assertSame('Old', $base['name'], 'other columns untouched');
            $this->assertSame(SensitiveValues::fingerprintOf($hash), $offered['password']);
            $this->assertSame(SensitiveValues::fingerprintOf('tok'), $offered['remember_token']);
            $this->assertStringNotContainsString(substr(json_encode($hash), 1, -1), $user->base_values.$user->offered_values);

            $this->assertSame(['remarks' => 'password'], json_decode(DB::table('sync_row_bases')->where('table_name', 'orders')->value('base_values'), true), 'tables without sensitive columns are not touched');
        });
    }
}
