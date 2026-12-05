<?php

namespace App\Console\Commands;

use App\Sync\Bootstrap\VesselImporter;
use App\Sync\Bootstrap\VesselPackageDownloader;
use Illuminate\Console\Command;
use Throwable;

/**
 * Loads the vessel data package into this (new) vessel server
 * (docs/vessel-bootstrap-design.md, section 6). Run by the server installer
 * ("Load vessel data"), or by hand: artisan.cmd navisuite:vessel-import <file>.
 */
class NaviSuiteVesselImport extends Command
{
    protected $signature = 'navisuite:vessel-import
        {file? : The vessel data package (.navisuite-vessel), e.g. from a USB stick}
        {--download : Download it from the cloud instead (exported there with navisuite:vessel-export)}
        {--force : Do not ask for confirmation}
        {--first-install : Used by the server installer: sync stays paused until the vessel data is loaded, even if this attempt fails}';

    protected $description = "Load this vessel's data from its package, once, on a new vessel server (vessel bootstrap)";

    public function handle(VesselImporter $importer, VesselPackageDownloader $downloader): int
    {
        $file = (string) $this->argument('file');
        if ($this->option('download') === ($file !== '')) {
            $this->error('Give either the package file or --download.');

            return self::FAILURE;
        }
        if ($this->option('first-install') && $importer->holdSyncForFirstLoad()) {
            $this->line('Sync is paused until the vessel data is loaded.');
        }
        if ($this->option('download')) {
            $this->line('Downloading the vessel data from the cloud...');
            try {
                $file = $downloader->download(fn (string $m) => $this->line("  {$m}"));
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        try {
            $manifest = $importer->inspect($file);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = array_sum(array_map(fn ($t) => (int) $t['rows'], $manifest['tables']));
        $this->line("Vessel data for {$manifest['vessel']['name']} (vessel {$manifest['vessel']['id']}): {$rows} records,");
        $this->line("exported from the cloud on {$manifest['created_at']} (release ".($manifest['release'] ?? 'unknown').').');
        if ($importer->resuming()) {
            $this->warn('An earlier load did not finish. It is started over.');
        }
        if (! $this->option('force') && ! $this->confirm('Load it into this server?')) {
            $this->line('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $result = $importer->import($file, fn (string $m) => $this->line("  {$m}"));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Loaded {$result['rows']} records for {$result['vessel']['name']}.");
        $this->line("Crew accounts that can sign in on board: {$result['crew']}");
        $this->line("Files to fetch from the cloud:          {$result['files_wanted']} (they follow by sync)");
        $this->line("Sync continues from stream position:    {$result['position']}");
        if ($result['crew'] === 0) {
            $this->warn('No crew account belongs to this vessel, so nobody can sign in on board yet. Add the crew in the office and sync.');
        }

        return self::SUCCESS;
    }
}
