<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Who can see the Inventory module (the stock.view permission), and which
 * vessel they're scoped to: a ship role its own vessel, an office role any.
 */
class InventoryGate
{
    public function canView(): bool
    {
        return auth()->check() && app(Access::class)->allows('stock.view');
    }

    public function isFleetWide(): bool
    {
        return (auth()->user()->role->user_type ?? null) !== 'ship';
    }

    /**
     * The vessel this request is scoped to. A ship user's own vessel always
     * wins; a fleet-wide viewer has to choose one via ?vessel_id=.
     */
    public function resolveVesselId(Request $request): int
    {
        if (! $this->isFleetWide()) {
            return (int) auth()->user()->role->vessel_id;
        }

        $vesselId = (int) $request->query('vessel_id');
        abort_unless(
            $vesselId > 0 && \App\Vessel::where('id', $vesselId)->where('status', true)->exists(),
            422,
            'Choose a vessel first.'
        );

        return $vesselId;
    }

    /**
     * Same vessel a ship user is locked to, but null ("the whole fleet")
     * rather than a hard 422 for a fleet-wide viewer who hasn't narrowed to
     * one - for reports that make sense summed across every vessel, unlike
     * Current Stock/the item card, which are always exactly one vessel's
     * own figures.
     */
    public function resolveOptionalVesselId(Request $request): ?int
    {
        if (! $this->isFleetWide()) {
            return (int) auth()->user()->role->vessel_id;
        }

        $vesselId = (int) $request->query('vessel_id');

        return $vesselId > 0 ? $vesselId : null;
    }
}
