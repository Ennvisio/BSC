<?php

namespace App\Console\Commands;

use App\Support\AppMode;
use App\Sync\Bootstrap\VesselExporter;
use App\Sync\Bootstrap\VesselPackage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes the vessel data package a new vessel server loads once
 * (docs/vessel-bootstrap-design.md). Runs on the cloud, over SSH (Q6).
 */
class NaviSuiteVesselExport extends Command
{
    protected $signature = 'navisuite:vessel-export
        {vessel : The vessel id}
        {--output= : Where to write the package (default: storage/app/vessel-exports/)}
        {--force : Do not ask for confirmation}';

    protected $description = "Export one vessel's data for its new onboard server (vessel bootstrap)";

    public function handle(AppMode $mode, VesselExporter $exporter): int
    {
        if (! $mode->isCloud()) {
            $this->error('This command only runs on the cloud server (APP_MODE=cloud).');

            return self::FAILURE;
        }
        $id = (string) $this->argument('vessel');
        $vessel = ctype_digit($id) ? DB::table('vessels')->where('id', (int) $id)->first(['id', 'name']) : null;
        if ($vessel === null) {
            $this->error("No vessel with id {$id}.");

            return self::FAILURE;
        }
        try {
            $exporter->nodeFor((int) $vessel->id);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line("This exports all of {$vessel->name}'s data (vessel {$vessel->id}) for its new onboard server,");
        $this->line('and marks the vessel as running its own server: from now on the office no longer');
        $this->line("changes the vessel's own records on the cloud (they come from the ship instead).");
        if (! $this->option('force') && ! $this->confirm('Continue?')) {
            $this->line('Cancelled. Nothing was changed.');

            return self::FAILURE;
        }

        $path = (string) ($this->option('output') ?: storage_path(sprintf(
            'app/vessel-exports/vessel-%d-%s.%s', $vessel->id, now()->format('Ymd-His'), VesselPackage::EXTENSION,
        )));

        try {
            $result = $exporter->export((int) $vessel->id, $path, true, fn (string $m) => $this->line("  {$m}"));
        } catch (Throwable $e) {
            $this->error('The export stopped, nothing was kept: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Vessel package ready: {$result['rows']} records in ".count($result['tables']).' tables, '.number_format($result['bytes'] / 1048576, 1).' MB.');
        $this->table(['Table', 'Records'], collect($result['tables'])->filter()->map(fn ($n, $t) => [$t, $n])->values()->all());
        $this->line("File:            {$result['path']}");
        $this->line("Stream position: {$result['position']} (the vessel continues from here)");
        if ($result['marked_offline']) {
            $this->line("{$vessel->name} is now marked as running its own server.");
        }
        foreach ($result['dangling'] as $d) {
            $this->warn("References to records not in the package: {$d}");
        }
        $this->newLine();
        $this->line('Only this vessel\'s server can open the file (it is encrypted with the vessel\'s sync token).');
        $this->line('Load it with the server installer ("Load vessel data"), by download or from this file.');

        return self::SUCCESS;
    }
}
