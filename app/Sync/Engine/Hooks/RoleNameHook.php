<?php

namespace App\Sync\Engine\Hooks;

use App\Sync\Engine\ApplyHook;
use App\Sync\Engine\ReceivingSide;
use App\Sync\SyncContext;
use Illuminate\Support\Facades\DB;

/**
 * Role names are unique in the office, but a change carries a role as it is
 * now, not each step. When a name passed from one role to another, the role
 * taking it can arrive while the other still holds it here, and the database
 * would refuse the change, leaving the ship on old permissions. The other
 * role's own change is on its way, so it is given a temporary name.
 */
class RoleNameHook implements ApplyHook
{
    public function prepare(string $table, array $values, ?object $local, ReceivingSide $side): array
    {
        if (isset($values['name'], $values['code'])) {
            $holder = DB::table($table)->where('name', $values['name'])->where('code', '<>', $values['code'])->first(['id', 'sync_uuid']);
            if ($holder !== null) {
                SyncContext::withoutCapture(fn () => DB::table($table)->where('id', $holder->id)->update(['name' => 'Renamed role '.$holder->sync_uuid]));
            }
        }

        return $values;
    }

    public function applied(string $table, array $event, string $source, ?object $before, ?object $after, ReceivingSide $side): void
    {
    }
}
