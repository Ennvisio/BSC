<?php

namespace App\Sync\Bootstrap;

use App\Support\AppMode;
use App\Sync\Engine\RowBases;
use App\Sync\Engine\SyncAgent;
use App\Sync\Files\FileColumns;
use App\Sync\Files\FileIndex;
use App\Sync\SyncContext;
use App\Sync\SyncCursors;
use App\Sync\SyncLogger;
use App\Sync\SyncState;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Loads a vessel data package into a new vessel server, once
 * (docs/vessel-bootstrap-design.md, section 6).
 *
 * Only a fresh server is accepted, so nothing anyone did on board can be
 * lost. Every check runs before anything changes. The rows go in exactly
 * as the cloud holds them (ids, sync identities and versions), with change
 * capture off, so nothing is sent back. The server then continues syncing
 * from the stream position the package was taken at.
 *
 * While it runs, and after a failed run, the sync service waits
 * (SyncAgent::cycle). Running it again starts the load over.
 */
class VesselImporter
{
    public const STATE = 'bootstrap';

    public const IN_PROGRESS = 'in_progress';

    public const DONE = 'done';

    public function __construct(
        private AppMode $mode,
        private SyncState $state,
        private SyncCursors $cursors,
        private RowBases $bases,
        private FileIndex $files,
        private SyncLogger $logger,
    ) {
    }

    /**
     * Opens and checks a package without changing anything.
     *
     * @return array the manifest
     */
    public function inspect(string $path): array
    {
        [$zip, $manifest] = $this->open($path);
        $zip->close();

        return $manifest;
    }

    /**
     * @param  Closure(string): void|null  $progress
     * @return array{package_id: string, vessel: array, position: int, rows: int, tables: array<string, int>, files_wanted: int, crew: int}
     */
    public function import(string $path, ?Closure $progress = null): array
    {
        $progress ??= fn (string $m) => null;
        $started = microtime(true);

        [$zip, $manifest, $key] = $this->open($path);
        try {
            $this->checkSchema($zip, $manifest, $key);
            if (! $this->resuming() && ($problems = $this->notFresh($manifest)) !== []) {
                throw new RuntimeException('This server already holds data, so the vessel data is not loaded (nothing was changed): '.implode(' ', $problems));
            }

            $lock = Cache::lock(SyncAgent::LOCK, 7200);
            if (! $lock->get()) {
                throw new RuntimeException('A sync cycle is running. Stop the NaviSuite-Sync service and try again (nothing was changed).');
            }
        } catch (Throwable $e) {
            $zip->close();
            throw $e;
        }

        $cloud = strtolower($manifest['cloud_node_id']);
        $this->state->put(self::STATE, ['status' => self::IN_PROGRESS, 'package_id' => $manifest['package_id'], 'started_at' => now()->toIso8601String()]);

        $this->foreignKeys(false);
        try {
            $counts = SyncContext::withoutCapture(function () use ($zip, $manifest, $key, $progress) {
                // Emptied first, records that refer to others before those
                // they refer to: a fresh server holds only what the install
                // pre-filled, but a half-finished earlier run left
                // requisitions naming users, which are never deleted while
                // named (PD-74).
                $progress('Clearing what the installation pre-filled, or an earlier load left...');
                foreach (array_reverse(array_keys($manifest['tables'])) as $table) {
                    DB::table($table)->delete();
                }
                $counts = [];
                foreach ($manifest['tables'] as $table => $entry) {
                    $progress("Loading {$table} ({$entry['rows']})...");
                    // Columns this database calculates itself are left to it,
                    // even where the cloud's database stores them.
                    $calculated = array_flip(app(\App\Sync\Engine\RowCodec::class)->generatedColumns($table));
                    foreach ($entry['parts'] as $part) {
                        $rows = $this->readPart($zip, $part, $key);
                        if ($calculated !== []) {
                            $rows = array_map(fn ($row) => array_diff_key($row, $calculated), $rows);
                        }
                        DB::transaction(function () use ($table, $rows) {
                            foreach (array_chunk($rows, 500) as $chunk) {
                                DB::table($table)->insert($chunk);
                            }
                        });
                    }
                    $counts[$table] = DB::table($table)->count();
                    if ($counts[$table] !== (int) $entry['rows']) {
                        throw new RuntimeException("{$table}: {$counts[$table]} records loaded, the package holds {$entry['rows']}.");
                    }
                }

                return $counts;
            });

            $progress('Recording what the cloud and this server agree on...');
            foreach ($manifest['bases']['parts'] as $part) {
                $this->bases->rememberMany($cloud, $this->readPart($zip, $part, $key));
            }
            $this->cursors->advance($cloud, SyncAgent::STREAM_PULL, (int) $manifest['position']);

            $progress('Listing the files to fetch from the cloud...');
            $wanted = $this->wantFiles(array_keys($manifest['tables']), $cloud);

            $vesselId = (int) $manifest['vessel']['id'];
            if (! DB::table('vessels')->where('id', $vesselId)->exists()) {
                throw new RuntimeException("The vessel's own record (id {$vesselId}) is missing after loading.");
            }
            $crew = DB::table('roles')->where('vessel_id', $vesselId)->where(fn ($q) => $q->where('user_type', 'ship')
                ->orWhereIn('role', array_keys(array_filter(\App\Role::TYPE_BY_ROLE, fn ($t) => $t === 'ship'))))->count();
        } catch (Throwable $e) {
            $this->foreignKeys(true);
            $zip->close();
            $lock->release();
            // Without the statement and its values, which are the records themselves.
            $reason = mb_substr(preg_replace('/\s+\(Connection: .*$/s', '', $e->getMessage()), 0, 1000);
            $this->logger->record('vessel-import', 'error', ['node_id' => $cloud, 'message' => 'Loading the vessel data stopped: '.$reason]);
            throw new RuntimeException($reason.' Sync stays paused; run the import again to start the load over.', 0, $e);
        }
        $this->foreignKeys(true);
        $zip->close();

        $rows = array_sum($counts);
        $this->state->put(self::STATE, [
            'status' => self::DONE, 'package_id' => $manifest['package_id'], 'position' => (int) $manifest['position'],
            'rows' => $rows, 'finished_at' => now()->toIso8601String(),
        ]);
        $lock->release();
        $this->logger->record('vessel-import', 'ok', [
            'node_id' => $cloud,
            'events' => $rows,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'message' => "Loaded {$manifest['vessel']['name']}: {$rows} records in ".count($counts)." tables; sync continues from position {$manifest['position']}; {$wanted} files to fetch.",
        ]);

        return [
            'package_id' => $manifest['package_id'], 'vessel' => $manifest['vessel'], 'position' => (int) $manifest['position'],
            'rows' => $rows, 'tables' => $counts, 'files_wanted' => $wanted, 'crew' => $crew,
        ];
    }

    public function resuming(): bool
    {
        return ($this->state->get(self::STATE)['status'] ?? null) === self::IN_PROGRESS;
    }

    /**
     * For the server installer: pause sync before the first load is tried,
     * so that if the load fails (nothing exported yet, no link) the empty
     * server does not start syncing on its own. Only on a fresh server.
     *
     * @return bool whether sync is now paused for the first load
     */
    public function holdSyncForFirstLoad(): bool
    {
        if ($this->resuming()) {
            return true;
        }
        if (DB::table('vessels')->exists() || DB::table('users')->exists() || DB::table('sync_inbox')->exists()
            || DB::table('sync_outbox')->whereNull('origin_node')->exists()) {
            return false; // not fresh: the load itself refuses, and sync is left alone
        }
        $this->state->put(self::STATE, ['status' => self::IN_PROGRESS, 'waiting' => true, 'since' => now()->toIso8601String()]);

        return true;
    }

    /** @return array{0: ZipArchive, 1: array, 2: string} */
    private function open(string $path): array
    {
        if (! $this->mode->isVessel() || $this->mode->vesselId() === null) {
            throw new RuntimeException('Vessel data is loaded on a vessel server only (APP_MODE=vessel, APP_VESSEL_ID set).');
        }
        $node = strtolower(trim((string) config('sync.node_id')));
        $token = (string) config('sync.node_token');
        if ($node === '' || $token === '') {
            throw new RuntimeException('This server has no sync node id or token yet. Enter them in the installer (or SYNC_NODE_ID and navisuite:secrets set sync_node_token).');
        }
        if (! is_file($path)) {
            throw new RuntimeException("File not found: {$path}");
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('This is not a vessel data package, or it is damaged.');
        }
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== VesselPackage::FORMAT || ! isset($manifest['package_id'], $manifest['mac'])) {
            $zip->close();
            throw new RuntimeException('This is not a vessel data package this release can read.');
        }
        $key = VesselPackage::keyFromToken($token, (string) $manifest['package_id']);
        if (! hash_equals(VesselPackage::mac($manifest, $key), (string) $manifest['mac'])) {
            $zip->close();
            throw new RuntimeException('This package is not for this server: it was made for another vessel or sync node, or it was changed.');
        }
        if ((int) $manifest['vessel']['id'] !== $this->mode->vesselId()) {
            $zip->close();
            throw new RuntimeException("This package is for vessel {$manifest['vessel']['id']}, but this server is vessel {$this->mode->vesselId()}.");
        }
        if (strtolower((string) $manifest['node_id']) !== $node) {
            $zip->close();
            throw new RuntimeException('This package was made for another sync node of this vessel. Export it again for the current node.');
        }

        return [$zip, $manifest, $key];
    }

    /** Same migrations, and every exported column exists here. Changes nothing. */
    private function checkSchema(ZipArchive $zip, array $manifest, string $key): void
    {
        $here = DB::table('migrations')->pluck('migration')->all();
        $missing = array_values(array_diff($manifest['migrations'], $here));
        $extra = array_values(array_diff($here, $manifest['migrations']));
        if ($missing !== [] || $extra !== []) {
            throw new RuntimeException('This server and the cloud are not on the same release, so their databases differ (nothing was changed). '
                .($missing === [] ? '' : 'Only the cloud has: '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ' and '.(count($missing) - 5).' more. ' : '. '))
                .($extra === [] ? '' : 'Only this server has: '.implode(', ', array_slice($extra, 0, 5)).(count($extra) > 5 ? ' and '.(count($extra) - 5).' more.' : '.')));
        }

        foreach ($manifest['tables'] as $table => $entry) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("The table {$table} does not exist on this server (nothing was changed).");
            }
            if (($entry['parts'] ?? []) === []) {
                continue;
            }
            $first = $this->readPart($zip, $entry['parts'][0], $key)[0] ?? [];
            $unknown = array_diff(array_keys($first), Schema::getColumnListing($table));
            if ($unknown !== []) {
                throw new RuntimeException("{$table} on this server has no column ".implode(', ', $unknown).' (nothing was changed).');
            }
        }
    }

    /** Why this server is not fresh, or [] when it is. @return list<string> */
    private function notFresh(array $manifest): array
    {
        $problems = [];
        if (DB::table('vessels')->exists()) {
            $problems[] = 'It already has a vessel record.';
        }
        if (DB::table('users')->exists()) {
            $problems[] = 'It already has users.';
        }
        if (DB::table('sync_inbox')->exists()) {
            $problems[] = 'It has already received changes from the cloud.';
        }
        if (DB::table('sync_outbox')->whereNull('origin_node')->exists()) {
            $problems[] = 'Changes were already made on this server.';
        }
        if ($this->cursors->position(strtolower($manifest['cloud_node_id']), SyncAgent::STREAM_PULL) > 0) {
            $problems[] = 'It has already synced with the cloud.';
        }

        return $problems;
    }

    /** @return list<array> */
    private function readPart(ZipArchive $zip, array $part, string $key): array
    {
        $blob = $zip->getFromName($part['name']);
        if ($blob === false || ! hash_equals((string) $part['sha256'], hash('sha256', $blob))) {
            throw new RuntimeException("{$part['name']} is missing or damaged in the package.");
        }
        $json = gzdecode(VesselPackage::decrypt($blob, $key, $part['name']));
        if ($json === false) {
            throw new RuntimeException("{$part['name']} is damaged.");
        }
        $rows = [];
        foreach (explode("\n", $json) as $line) {
            if ($line !== '') {
                $rows[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return $rows;
    }

    /** Every file the loaded records name: present here, or wanted from the cloud. */
    private function wantFiles(array $tables, string $cloud): int
    {
        $wanted = 0;
        foreach ($tables as $table) {
            if (FileColumns::forTable($table) === []) {
                continue;
            }
            foreach (DB::table($table)->orderBy('id')->lazyById(1000) as $row) {
                $uuid = $this->files->uuidOf($table, $row);
                foreach ($this->files->columnsOf($table, $row) as $column => $file) {
                    if ($this->files->reconcile($table, $uuid, $column, $file['path'], $file['sha256'], $file['size'], $cloud) === FileIndex::WANTED) {
                        $wanted++;
                    }
                }
            }
        }

        return $wanted;
    }

    private function foreignKeys(bool $on): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('SET FOREIGN_KEY_CHECKS='.($on ? '1' : '0'));
        } elseif ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = '.($on ? 'ON' : 'OFF'));
        }
    }
}
