<?php

namespace Tests\Unit\Deploy;

use App\Sync\Engine\ReplicationRules;
use Tests\TestCase;

/** A new vessel server synchronises everything that has a rule, without editing .env by hand. */
class VesselSyncTablesTest extends TestCase
{
    public function test_the_vessel_settings_template_lists_every_table_with_a_rule(): void
    {
        preg_match('/^SYNC_TABLES=([^\r\n]*)/m', (string) file_get_contents(base_path('.env.vessel.example')), $m);
        config(['sync.enabled_tables' => $m[1] ?? '']);
        $rules = app(ReplicationRules::class);

        $this->assertSame([], array_values(array_diff(array_keys($rules->defined()), $rules->enabled())));
        $this->assertSame([], array_values(array_diff($rules->listed(), array_keys($rules->defined()))), 'nothing listed without a rule');
        $this->assertSame([], $rules->warnings());
    }
}
