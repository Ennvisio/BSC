<?php

namespace App\Sync;

use App\Sync\Engine\ReplicationRules;
use App\Sync\Models\SyncNode;
use Illuminate\Support\Facades\DB;

/**
 * Whether a vessel's own server can hold the roles made in the office
 * (dynamic roles, step 3). Cloud side.
 *
 * Changes travel in the order they were made, so a role made before its user
 * arrives before them. That fails only for a server on an older release: it
 * refuses the roles and never asks for them again. So such a vessel's crew
 * get no new role, and the first time it connects with the new release every
 * role is queued for it once.
 */
class RoleDelivery
{
    public const TABLE = 'role_definitions';

    /** A server that has run this migration knows the table and its rule. */
    public const SINCE = '2026_12_13_110000_add_sync_columns_to_role_definitions_table';

    public function __construct(private ReplicationRules $rules, private SyncRegistry $registry)
    {
    }

    /** The vessel's server has connected with a release that takes roles. */
    public function reaches(int $vesselId): bool
    {
        return $this->rules->isEnabled(self::TABLE)
            && SyncNode::query()->where('kind', SyncNode::KIND_VESSEL)->where('vessel_id', $vesselId)->get()
                ->contains(fn (SyncNode $node) => $node->isActive() && $this->knows($node->schema_version));
    }

    /** Called at each handshake, with the newest migration the vessel reported before. */
    public function connected(SyncNode $node, ?string $previousSchema): void
    {
        if ($this->knows($previousSchema) || ! $this->knows($node->schema_version) || ! $this->rules->isEnabled(self::TABLE)) {
            return;
        }

        $ids = DB::table(self::TABLE)->orderBy('id')->pluck('id')->all();
        (new VesselDepartures($this->registry))->queueFor((int) $node->vessel_id, [self::TABLE => $ids]);
    }

    /** Migration names start with their date, so a later one sorts after. */
    private function knows(?string $schema): bool
    {
        return $schema !== null && strcmp($schema, self::SINCE) >= 0;
    }
}
