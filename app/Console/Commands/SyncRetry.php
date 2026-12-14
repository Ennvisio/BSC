<?php

namespace App\Console\Commands;

use App\Sync\Engine\SyncMaintenance;
use Illuminate\Console\Command;

class SyncRetry extends Command
{
    protected $signature = 'sync:retry {--failed : Also retry changes that failed, e.g. after enabling a table or fixing a cause}';

    protected $description = 'Apply again received changes that are waiting or (with --failed) that failed';

    public function handle(SyncMaintenance $maintenance): int
    {
        // In committed batches of 1,000, with progress: a large backlog no
        // longer runs as one transaction (Windows shakedown, Checkpoint 13).
        $results = $maintenance->retry((bool) $this->option('failed'), 1000, fn (string $m) => $this->line("  {$m}"));
        if ($results === []) {
            $this->info('Nothing is waiting.');

            return self::SUCCESS;
        }
        $this->table(['From node', 'Applied', 'Still waiting', 'Failed'], collect($results)->map(fn ($r, $n) => [$n, $r['applied'], $r['deferred'], $r['failed']])->values()->all());

        return self::SUCCESS;
    }
}
