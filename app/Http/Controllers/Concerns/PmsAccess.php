<?php

namespace App\Http\Controllers\Concerns;

use App\Vessel;
use Illuminate\Http\Request;

/**
 * Who can see and change what in the PMS module. Which roles may view, edit,
 * delete, approve and maintain the lists are the pms.* permissions
 * (App\Support\PermissionCatalog); this adds the rules about vessels:
 *
 *  - A vessel's component tree and running hours belong to that vessel: its
 *    crew maintain their own and can't see anyone else's.
 *  - Office roles work on any vessel, but a vessel that runs its own server
 *    is read-only to them apart from approving jobs.
 */
trait PmsAccess
{
    protected function pmsRole(): ?string
    {
        return auth()->user()->role->role ?? null;
    }

    protected function pmsAllows(string $permission): bool
    {
        return app(\App\Support\Access::class)->allows($permission);
    }

    protected function pmsIsShip(): bool
    {
        return (auth()->user()->role->user_type ?? null) === 'ship';
    }

    protected function canManagePmsMasterData(): bool
    {
        return $this->pmsAllows('pms.lists');
    }

    protected function authorizePmsMasterData(): void
    {
        abort_unless($this->canManagePmsMasterData(), 403, 'Your role cannot change the PMS lists.');
    }

    protected function authorizePmsView(): void
    {
        abort_unless(
            $this->pmsAllows('pms.view'),
            403,
            'You do not have access to the PMS module.'
        );
    }

    /** Can the current user change this vessel's components and readings? */
    protected function canEditPmsVessel(int $vesselId): bool
    {
        return $this->pmsAllows('pms.edit') && $this->ownsPmsRecordsOf($vesselId);
    }

    protected function authorizePmsDelete(int $vesselId): void
    {
        abort_unless($this->pmsAllows('pms.delete') && $this->ownsPmsRecordsOf($vesselId), 403, 'You cannot delete this vessel\'s PMS records.');
    }

    /** Whether this vessel's records are kept where the current user is working. */
    private function ownsPmsRecordsOf(int $vesselId): bool
    {
        if (! $this->pmsIsShip()) {
            // Once a vessel runs its own server, its PMS records are kept on
            // board; the office copy is read-only apart from approving jobs
            // (roadmap Q2). Edits here would never reach the vessel.
            $mode = app(\App\Support\AppMode::class);

            return ! ($mode->isCloud()
                && config('navisuite.cloud.lock_offline_vessels', true)
                && $mode->vesselIsOfflineEnabled($vesselId));
        }

        return (int) auth()->user()->role->vessel_id === $vesselId;
    }

    protected function authorizePmsEdit(int $vesselId): void
    {
        abort_unless($this->canEditPmsVessel($vesselId), 403, 'You cannot change this vessel\'s PMS records.');
    }

    /**
     * Raising a requisition is the requisition module's own rule (its 'member'
     * middleware): whoever raises item requisitions on this vessel, for their own vessel.
     */
    protected function canRequisitionForVessel(int $vesselId): bool
    {
        return $this->pmsIsShip()
            && app(\App\Support\RequisitionRaiser::class)->sideOfUser(auth()->user(), \App\Support\RequisitionRaiser::ITEM) !== null
            && (int) auth()->user()->role->vessel_id === $vesselId;
    }

    /** Approving a completed job is an office sign-off: never the ship that did the work. */
    protected function canApprovePmsJobs(): bool
    {
        return ! $this->pmsIsShip() && $this->pmsAllows('pms.approve');
    }

    /**
     * The vessel being looked at. A ship user is always pinned to their own
     * - never read from the request, so they can't page through another
     * ship's equipment by editing the URL. Shore users pick one, defaulting
     * to the first active vessel.
     */
    protected function pmsVessel(Request $request): Vessel
    {
        if ($this->pmsIsShip()) {
            return Vessel::findOrFail(auth()->user()->role->vessel_id);
        }

        $vessel = $request->filled('vessel_id')
            ? Vessel::where('status', true)->find((int) $request->vessel_id)
            : null;

        return $vessel ?? Vessel::where('status', true)->orderBy('name')->firstOrFail();
    }

    /** The vessel a stored record belongs to must be one this user can view. */
    protected function authorizePmsVesselView(int $vesselId): void
    {
        $this->authorizePmsView();

        if ($this->pmsIsShip()) {
            abort_unless((int) auth()->user()->role->vessel_id === $vesselId, 403);
        }
    }
}
