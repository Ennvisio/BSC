<?php

use App\Sync\SensitiveValues;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PD-37 item 2 (approved 2026-12-02): sync_row_bases kept copies of
 * password hashes, because the users table merges by column and its base
 * held every shared column, password included. Bases now keep a one-way
 * fingerprint instead (App\Sync\Engine\RowBases, SensitiveValues). This
 * converts the bases already stored. Only the bookkeeping changes: no user,
 * password or synced row is touched, and conflicts are decided as before.
 *
 * Safe to run again: values that already are fingerprints are left alone.
 * Not reversed: the hashes are deliberately not kept anywhere to restore.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sync_row_bases')) {
            return;
        }
        $tables = array_keys((array) config('sync.sensitive_columns', []));
        if ($tables === []) {
            return;
        }

        DB::table('sync_row_bases')
            ->whereIn('table_name', $tables)
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $update = [];
                    foreach (['base_values', 'offered_values'] as $field) {
                        if ($row->{$field} === null) {
                            continue;
                        }
                        $values = json_decode($row->{$field}, true);
                        if (! is_array($values)) {
                            continue;
                        }
                        $fingerprinted = SensitiveValues::fingerprint($row->table_name, $values);
                        if ($fingerprinted !== $values) {
                            $update[$field] = json_encode($fingerprinted, JSON_UNESCAPED_UNICODE);
                        }
                    }
                    if ($update !== []) {
                        DB::table('sync_row_bases')->where('id', $row->id)->update($update);
                    }
                }
            });
    }

    public function down(): void
    {
        // Not reversed: the password hashes are deliberately not kept.
    }
};
