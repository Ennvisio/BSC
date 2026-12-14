<?php

use App\Sync\SyncContext;
use App\Sync\SyncSql;
use App\Sync\TriggerBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dynamic roles, step 3: gives role definitions a global identity and a
 * version, so the office can send them to ships (same columns as
 * 2026_11_21_100100_add_sync_columns_to_synced_tables). Additive, and an
 * interrupted run can be repeated.
 *
 * Every server adds the built-in roles itself, so their id is worked out
 * from the role code: the same role has the same id everywhere, without the
 * servers having spoken. A role made in the office gets a random id.
 *
 * The capture triggers are installed afterwards by `sync:triggers install`.
 */
return new class extends Migration
{
    /** Read by the test that every registered table gets its sync columns. */
    private const WITH_SYNC_UUID = ['role_definitions'];

    /** Never change: the built-in roles' ids on every server depend on it. */
    private const NAMESPACE = '6f1d2a52-3c0e-4d7b-9a44-5b8e0c7f2d10';

    public function up(): void
    {
        foreach (self::WITH_SYNC_UUID as $table) {
            if (! Schema::hasTable($table)) {
                continue; // partial schemas (tests) have fewer tables
            }
            if (! Schema::hasColumn($table, 'sync_uuid')) {
                Schema::table($table, fn (Blueprint $t) => $t->char('sync_uuid', 36)->nullable());
            }
            if (! Schema::hasColumn($table, 'sync_version')) {
                Schema::table($table, fn (Blueprint $t) => $t->unsignedInteger('sync_version')->default(1));
            }

            // Filling in an id is not a change to the data.
            SyncContext::withoutCapture(function () use ($table) {
                foreach (DB::table($table)->whereNull('sync_uuid')->get(['id', 'code', 'is_builtin']) as $row) {
                    DB::table($table)->where('id', $row->id)->update([
                        'sync_uuid' => $row->is_builtin ? $this->builtInId($row->code) : (string) Str::uuid(),
                    ]);
                }
            });

            if (! Schema::hasIndex($table, $table.'_sync_uuid_unique')) {
                Schema::table($table, fn (Blueprint $t) => $t->unique('sync_uuid'));
            }
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        foreach (self::WITH_SYNC_UUID as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            // Its capture triggers use these columns.
            SyncSql::assertSupported($driver);
            foreach (app(TriggerBuilder::class)->dropStatements($driver, $table) as $sql) {
                DB::unprepared($sql);
            }
            if (Schema::hasIndex($table, $table.'_sync_uuid_unique')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($table.'_sync_uuid_unique'));
            }
            foreach (['sync_uuid', 'sync_version'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }

    private function builtInId(string $code): string
    {
        return \Ramsey\Uuid\Uuid::uuid5(self::NAMESPACE, $code)->toString();
    }
};
