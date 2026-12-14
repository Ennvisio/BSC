<?php

namespace App\Sync\Bootstrap;

use App\Support\AppMode;
use App\Sync\Engine\OutboxSequencer;
use App\Sync\Engine\ReplicationRules;
use App\Sync\Engine\RowBases;
use App\Sync\Engine\RowCodec;
use App\Sync\Engine\SyncServer;
use App\Sync\Files\FileColumns;
use App\Sync\Models\SyncNode;
use App\Sync\SensitiveValues;
use App\Sync\SyncCursors;
use App\Sync\SyncLogger;
use App\Sync\SyncNodes;
use App\Sync\SyncRegistry;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Builds a vessel data package on the cloud (docs/vessel-bootstrap-design.md,
 * section 5): everything the vessel holds on the cloud, as one consistent
 * snapshot, with the ids and sync identities unchanged.
 *
 * Rows are chosen exactly as the cloud's pull chooses them for this vessel
 * (SyncServer::pull, ChangePackager): its own rows and fleet-wide ones,
 * office users' passwords redacted, attachments only when they belong to
 * the vessel or are carried by its records. Unlike the pull, the vessel's
 * own records that only travel up (PMS, stock history, equipment) are
 * included too: that is what the package is for.
 */
class VesselExporter
{
    /** @var array<string, array<int|string, true>> table => exported primary keys */
    private array $exported = [];

    /** @var array<string, array<string, list<int|string>>> table => column => referenced keys */
    private array $references = [];

    public function __construct(
        private AppMode $mode,
        private SyncRegistry $registry,
        private ReplicationRules $rules,
        private RowCodec $codec,
        private RowBases $bases,
        private OutboxSequencer $sequencer,
        private SyncCursors $cursors,
        private SyncNodes $nodes,
        private SyncLogger $logger,
    ) {
    }

    /** The vessel's active node, or why there is none. */
    /**
     * The migrations the vessel must have: those run here that are part of
     * this release. A database copied from an older installation can record
     * one whose file no release holds; no vessel server could ever have it.
     * It is named in the export's output.
     *
     * @return list<string>
     */
    private function releaseMigrations(Closure $progress): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]);
        $ran = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        if (($unknown = array_values(array_filter($ran, fn ($m) => ! isset($files[$m])))) !== []) {
            $progress('Recorded in this database but not part of this release, so not asked of the vessel: '.implode(', ', $unknown).'.');
        }

        return array_values(array_filter($ran, fn ($m) => isset($files[$m])));
    }

    public function nodeFor(int $vesselId): SyncNode
    {
        $nodes = SyncNode::query()->where('kind', SyncNode::KIND_VESSEL)->where('vessel_id', $vesselId)->get()
            ->filter(fn (SyncNode $n) => $n->isActive() && $n->token_hash !== null)->values();
        if ($nodes->count() !== 1) {
            throw new RuntimeException($nodes->isEmpty()
                ? "Vessel {$vesselId} has no active sync node. Register it first: php artisan sync:register-node vessel --vessel={$vesselId}"
                : "Vessel {$vesselId} has more than one active node. Retire the old one with sync:register-node --replace.");
        }

        return $nodes->first();
    }

    /**
     * @param  Closure(string): void|null  $progress
     * @return array{path: string, package_id: string, position: int, rows: int, bytes: int, tables: array<string, int>, dangling: list<string>, marked_offline: bool}
     */
    public function export(int $vesselId, string $path, bool $markOffline = true, ?Closure $progress = null): array
    {
        $progress ??= fn (string $m) => null;
        $started = microtime(true);

        // ------------------------------------------------------------ checks
        if (! $this->mode->isCloud()) {
            throw new RuntimeException('A vessel package is made on the cloud server only.');
        }
        $cloudNode = $this->nodes->thisNodeId();
        if ($cloudNode === null) {
            throw new RuntimeException('Sync is not set up on this server (SYNC_NODE_ID).');
        }
        $vessel = DB::table('vessels')->where('id', $vesselId)->first();
        if ($vessel === null) {
            throw new RuntimeException("No vessel with id {$vesselId}.");
        }
        $node = $this->nodeFor($vesselId);
        $tables = $this->tables();
        $this->exported = [];
        $this->references = [];

        // ------------------------------------------------------------ offline (Q3)
        $markedOffline = false;
        if ($markOffline && Schema::hasColumn('vessels', 'offline_enabled_at') && $vessel->offline_enabled_at === null) {
            DB::table('vessels')->where('id', $vesselId)->whereNull('offline_enabled_at')->update(['offline_enabled_at' => now()]);
            $markedOffline = true;
            $progress("{$vessel->name} is now marked as running its own server.");
        }

        // ------------------------------------------------------------ position first
        // Taken before any row is read: a change made while the export runs is
        // then both in the package and in the stream after P, and the second
        // copy is recognised as unchanged. Taken after, it could be missed.
        $this->sequencer->sequence();
        $position = $this->sequencer->highWater();

        $packageId = (string) Str::uuid();
        $key = VesselPackage::keyFromTokenHash((string) $node->token_hash, $packageId);
        $work = storage_path('app/vessel-exports/.work-'.$packageId);
        File::ensureDirectoryExists($work);

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        DB::beginTransaction();
        try {
            $carried = $this->carriedKeys($tables, $vesselId);
            $manifestTables = [];
            $counts = [];
            $baseParts = new PartWriter($work, VesselPackage::BASES);

            foreach ($tables as $table) {
                $progress("Reading {$table}...");
                $parts = new PartWriter($work, $table);
                $counts[$table] = $this->exportTable($table, $vesselId, $carried, $parts, $baseParts, $node->node_id);
                $manifestTables[$table] = ['rows' => $counts[$table], 'parts' => $parts->close()];
            }
            $baseManifest = ['rows' => $baseParts->rows(), 'parts' => $baseParts->close()];

            $this->cursors->advance($node->node_id, SyncServer::STREAM_PULL, $position);
            $dangling = $this->dangling();

            $manifest = [
                'format' => VesselPackage::FORMAT,
                'package_id' => $packageId,
                'created_at' => now()->toIso8601String(),
                'created_by' => get_current_user() ?: 'unknown',
                'vessel' => ['id' => $vesselId, 'name' => $vessel->name],
                'node_id' => strtolower($node->node_id),
                'cloud_node_id' => strtolower($cloudNode),
                'position' => $position,
                'release' => config('navisuite.release'),
                'migrations' => $this->releaseMigrations($progress),
                'enabled_tables' => $this->rules->enabled(),
                'tables' => $manifestTables,
                'bases' => $baseManifest,
                'dangling' => $dangling,
            ];
            $bytes = $this->writeZip($path, $manifest, $key, $work);

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            File::deleteDirectory($work);
            File::delete($path.'.part');
            throw $e;
        }
        File::deleteDirectory($work);

        $rows = array_sum($counts);
        $this->logger->record('vessel-export', $dangling === [] ? 'ok' : 'warning', [
            'node_id' => $node->node_id,
            'events' => $rows,
            'bytes' => $bytes,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'message' => "Vessel package for {$vessel->name} (vessel {$vesselId}): {$rows} rows in ".count($tables)." tables, stream position {$position}.",
            'context' => $dangling === [] ? null : json_encode(['dangling_references' => $dangling]),
        ]);

        return [
            'path' => $path, 'package_id' => $packageId, 'position' => $position, 'rows' => $rows, 'bytes' => $bytes,
            'tables' => $counts, 'dangling' => $dangling, 'marked_offline' => $markedOffline,
        ];
    }

    /**
     * Every enabled sync table plus the Q4 tables, parents before the tables
     * that refer to them.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $candidates = array_values(array_filter(
            $this->registry->tableNames(),
            fn ($t) => Schema::hasTable($t) && ($this->rules->isEnabled($t) || in_array($t, VesselPackage::EXTRA_TABLES, true)),
        ));

        $sorted = [];
        $visiting = [];
        $visit = function (string $table) use (&$visit, &$sorted, &$visiting, $candidates) {
            if (isset($sorted[$table]) || isset($visiting[$table])) {
                return;
            }
            $visiting[$table] = true;
            foreach ($this->referencesOf($table) as $referenced) {
                if ($referenced !== $table && in_array($referenced, $candidates, true)) {
                    $visit($referenced);
                }
            }
            unset($visiting[$table]);
            $sorted[$table] = true;
        };
        foreach ($candidates as $table) {
            $visit($table);
        }

        return array_keys($sorted);
    }

    /** @return array<string, string> column => referenced table */
    private function referencesOf(string $table): array
    {
        return $this->rules->rule($table) === null ? [] : $this->rules->references($table);
    }

    /**
     * Rows of tables that are sent only when something carries them
     * (attachments): the keys the vessel's own records point at.
     *
     * @return array<string, list<int|string>>
     */
    private function carriedKeys(array $tables, int $vesselId): array
    {
        $carried = [];
        foreach ($tables as $table) {
            if ($this->rules->rule($table) === null) {
                continue;
            }
            foreach ($this->rules->carries($table) as $column => $carriedTable) {
                $keys = $this->scoped($table, $vesselId)->whereNotNull("t.{$column}")->distinct()->pluck("t.{$column}")->all();
                $carried[$carriedTable] = array_values(array_unique([...($carried[$carriedTable] ?? []), ...$keys]));
            }
        }

        return $carried;
    }

    /** The rows of $table the vessel receives (see the class comment). */
    private function scoped(string $table, int $vesselId, array $carried = []): \Illuminate\Database\Query\Builder
    {
        $query = DB::table("{$table} as t");
        $expression = $this->registry->definition($table)['vessel'];
        if ($expression === null) {
            return $query; // fleet-wide
        }
        $sql = str_replace('{row}', 't', $expression);
        $rule = $this->rules->rule($table);

        if ($rule !== null && $this->rules->strictScope($table)) {
            $uuid = $this->registry->uuidColumn($table);

            return $query->where(function ($q) use ($sql, $vesselId, $carried, $table, $uuid) {
                $q->whereRaw("({$sql}) = ?", [$vesselId]);
                foreach (array_chunk($carried[$table] ?? [], 1000) as $chunk) {
                    $q->orWhereIn('t.id', $chunk);
                }
                $q->orWhereIn("t.{$uuid}", DB::table('sync_file_grants')->where('vessel_id', $vesselId)->where('table_name', $table)->select('row_uuid'));
            });
        }
        if ($rule === null || ($rule['direction'] ?? null) === 'up') {
            // Records that only travel up, or have no rule: only this vessel's.
            return $query->whereRaw("({$sql}) = ?", [$vesselId]);
        }

        return $query->where(fn ($q) => $q->whereRaw("({$sql}) = ?", [$vesselId])->orWhereRaw("({$sql}) IS NULL"));
    }

    private function exportTable(string $table, int $vesselId, array $carried, PartWriter $parts, PartWriter $baseParts, string $nodeId): int
    {
        $rule = $this->rules->rule($table);
        $expression = $this->registry->definition($table)['vessel'];
        $uuidColumn = $this->registry->uuidColumn($table);
        // Local columns never travel in sync, but a new vessel starts from the
        // cloud's values: the stock on board (vessel_items.stock_qty) and each
        // item's key (items.item_key). Only a sensitive one stays behind
        // (users.remember_token, a sign-in token of this server). Generated
        // columns are computed by the database itself.
        $dropped = array_flip([
            ...array_intersect($rule['local_columns'] ?? [], SensitiveValues::columns($table)),
            ...$this->codec->generatedColumns($table),
        ]);
        $redact = $rule === null ? [] : $this->rules->redactions($table);
        $references = $this->referencesOf($table);
        $merges = $rule !== null && $this->rules->usesBases($table);
        $hasFiles = FileColumns::forTable($table) !== [];

        $query = $this->scoped($table, $vesselId, $carried)->select('t.*');
        if ($expression !== null) {
            $query->selectRaw('('.str_replace('{row}', 't', $expression).') as __ns_vessel');
        }

        $count = 0;
        $baseBatch = [];
        $grantBatch = [];
        foreach ($query->lazyById(2000, 't.id', 'id') as $row) {
            $values = (array) $row;
            $own = $expression === null || (isset($values['__ns_vessel']) && (int) $values['__ns_vessel'] === $vesselId);
            unset($values['__ns_vessel']);
            $values = array_diff_key($values, $dropped);
            if ($redact !== [] && ! $own) {
                $values = array_replace($values, array_intersect_key($redact, $values));
            }
            $parts->write($values);
            $count++;

            $this->exported[$table][$values['id']] = true;
            foreach ($references as $column => $referenced) {
                if (($values[$column] ?? null) !== null) {
                    $this->references[$table.'.'.$column][$referenced][] = $values[$column];
                }
            }
            $uuid = strtolower((string) ($values[$uuidColumn] ?? ''));
            if ($merges && $uuid !== '') {
                $baseBatch[$uuid] = $own;
            }
            if ($hasFiles && $uuid !== '') {
                $grantBatch[] = ['vessel_id' => $vesselId, 'table_name' => $table, 'row_uuid' => $uuid, 'created_at' => now()];
            }
            if (count($baseBatch) >= 500) {
                $this->writeBases($table, $baseBatch, $redact, $baseParts, $nodeId);
                $baseBatch = [];
            }
            if (count($grantBatch) >= 500) {
                DB::table('sync_file_grants')->insertOrIgnore($grantBatch);
                $grantBatch = [];
            }
        }
        if ($baseBatch !== []) {
            $this->writeBases($table, $baseBatch, $redact, $baseParts, $nodeId);
        }
        if ($grantBatch !== []) {
            DB::table('sync_file_grants')->insertOrIgnore($grantBatch);
        }

        return $count;
    }

    /**
     * Row bases for column-merged tables: the values as they travel
     * (references as UUIDs), what both sides hold after the bootstrap. The
     * cloud keeps them for this vessel's node; the package carries them for
     * the vessel. Sensitive columns only as fingerprints (Q5).
     *
     * @param  array<string, bool>  $batch  uuid => the row belongs to this vessel
     */
    private function writeBases(string $table, array $batch, array $redact, PartWriter $baseParts, string $nodeId): void
    {
        foreach ($this->codec->encodeCurrent($table, array_keys($batch)) as $uuid => $encoded) {
            $values = $encoded['values'];
            if ($redact !== [] && ! ($batch[$uuid] ?? false)) {
                $values = array_replace($values, array_intersect_key($redact, $values));
            }
            $values = SensitiveValues::fingerprint($table, $values);
            $this->bases->remember($nodeId, $table, $uuid, $values);
            $baseParts->write(['t' => $table, 'u' => $uuid, 'v' => $values]);
        }
    }

    /** References to rows the package does not hold, per table.column. @return list<string> */
    private function dangling(): array
    {
        $found = [];
        foreach ($this->references as $where => $byTable) {
            foreach ($byTable as $referenced => $keys) {
                $missing = 0;
                foreach ($keys as $key) {
                    if (! isset($this->exported[$referenced][$key])) {
                        $missing++;
                    }
                }
                if ($missing > 0) {
                    $found[] = "{$where} -> {$referenced}: {$missing}";
                }
            }
        }

        return $found;
    }

    private function writeZip(string $path, array $manifest, string $key, string $work): int
    {
        File::ensureDirectoryExists(dirname($path));
        $temporary = $path.'.part';
        File::delete($temporary);

        $zip = new ZipArchive();
        if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot write {$temporary}.");
        }
        $allParts = [...array_merge(...array_values(array_map(fn ($t) => $t['parts'], $manifest['tables']))), ...$manifest['bases']['parts']];
        foreach ($allParts as &$part) {
            $blob = VesselPackage::encrypt((string) file_get_contents($work.'/'.$part['file']), $key, $part['name']);
            $part['sha256'] = hash('sha256', $blob);
            $zip->addFromString($part['name'], $blob);
            $zip->setCompressionName($part['name'], ZipArchive::CM_STORE);
        }
        unset($part);
        // The checksums now known, written back into the manifest.
        $byName = array_column($allParts, 'sha256', 'name');
        foreach ($manifest['tables'] as &$entry) {
            foreach ($entry['parts'] as &$p) {
                $p['sha256'] = $byName[$p['name']];
                unset($p['file']);
            }
            unset($p);
        }
        unset($entry);
        foreach ($manifest['bases']['parts'] as &$p) {
            $p['sha256'] = $byName[$p['name']];
            unset($p['file']);
        }
        unset($p);

        $manifest['mac'] = VesselPackage::mac($manifest, $key);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (! $zip->close()) {
            throw new RuntimeException("Cannot finish {$temporary}.");
        }
        File::move($temporary, $path);

        return (int) filesize($path);
    }
}
