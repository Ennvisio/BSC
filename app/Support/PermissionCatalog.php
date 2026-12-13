<?php

namespace App\Support;

/**
 * Every permission a role can be given, approved by the owner on 2026-12-13
 * (docs/role-permissions-proposal.md section 3), and which built-in roles have
 * it by default: exactly the access they had before roles became editable.
 *
 * Each entry is [label, side, default roles, required permission]. The side is
 * which roles may be given it: 'office', 'ship' or 'both'. Every delete is
 * 'office' because vessel users never delete records (ADR-006).
 *
 * Raising, approving and the rest of the requisition workflow are not here:
 * they belong to the built-in roles and cannot be ticked.
 */
final class PermissionCatalog
{
    private const SRD_OFFICERS = ['dgm-srd', 'agm-srd', 'am-srd', 'superintendent-srd'];

    private const SUPERINTENDENTS = ['technical-superintendent', 'marine-superintendent'];

    private const SSM = ['dgm-ssm', 'agm-ssm', 'am-ssm', 'superintendent-ssm'];

    private const SHIP_OFFICERS = ['master', 'chief-engineer', 'chief-officer', 'second-engineer'];

    private const SHIP = [...self::SHIP_OFFICERS, 'operator'];

    private const SRD = ['super-admin', 'gm-srd', ...self::SRD_OFFICERS];

    private const OFFICE = [...self::SRD, ...self::SUPERINTENDENTS, ...self::SSM];

    private const RECORD_KEEPERS = [...self::OFFICE, 'master', 'chief-engineer'];

    private const MODULES = [
        'Fleet records' => [
            'certificates.view' => ['View certificates', 'both', self::RECORD_KEEPERS, null],
            'certificates.edit' => ['Add and edit certificates', 'both', self::RECORD_KEEPERS, 'certificates.view'],
            'certificates.delete' => ['Delete certificates', 'office', self::OFFICE, 'certificates.view'],
            'surveys.view' => ['View surveys', 'both', self::RECORD_KEEPERS, null],
            'surveys.edit' => ['Add and edit surveys', 'both', self::RECORD_KEEPERS, 'surveys.view'],
            'surveys.delete' => ['Delete surveys', 'office', self::OFFICE, 'surveys.view'],
            'vessels.view' => ['View vessels', 'office', self::OFFICE, null],
            'vessels.edit' => ['Add and edit vessels', 'office', ['super-admin', 'gm-srd'], 'vessels.view'],
            'vessels.delete' => ['Deactivate or delete vessels', 'office', ['super-admin'], 'vessels.view'],
            'equipment.view' => ['View equipment list', 'both', ['super-admin', ...self::SHIP], null],
            'equipment.edit' => ['Add, edit and upload equipment', 'both', ['super-admin', ...self::SHIP], 'equipment.view'],
            'equipment.delete' => ['Delete equipment', 'office', ['super-admin'], 'equipment.view'],
        ],
        'Reference lists' => [
            'requisition_categories.view' => ['View requisition categories', 'office', self::OFFICE, null],
            'requisition_categories.manage' => ['Manage requisition categories', 'office', ['super-admin'], 'requisition_categories.view'],
            'certificate_categories.manage' => ['View, add and edit certificate categories', 'both', [...self::OFFICE, ...self::SHIP], null],
            'certificate_categories.delete' => ['Delete certificate categories', 'office', self::OFFICE, 'certificate_categories.manage'],
            'budget_groups.manage' => ['View, add and edit budget groups', 'both', ['super-admin', ...self::SHIP], null],
            'budget_groups.delete' => ['Delete budget groups', 'office', ['super-admin'], 'budget_groups.manage'],
        ],
        'Inventory and stock' => [
            'stock.view' => ['View current stock and movements', 'both', [...self::SRD, ...self::SSM, ...self::SHIP], null],
            'stock.report' => ['View stock report', 'both', [...self::SRD, ...self::SSM, 'master', 'chief-engineer'], null],
            'catalog.import' => ['Import catalog and add items', 'both', [...self::OFFICE, ...self::SHIP], null],
            'catalog.edit' => ['Edit catalog items', 'both', [...self::OFFICE, ...self::SHIP], null],
            'catalog.delete' => ['Delete catalog items', 'office', self::OFFICE, null],
            'stock.update' => ['Update vessel stock', 'ship', ['master', 'chief-officer', 'second-engineer'], null],
            'consumption.log' => ['Log consumption', 'ship', ['chief-officer', 'second-engineer'], 'consumption.view'],
            'consumption.view' => ['View consumption log', 'ship', self::SHIP, null],
        ],
        'Requisitions' => [
            'requisitions.view' => ['View item requisitions', 'both', [...self::OFFICE, ...self::SHIP], null],
            'service_requisitions.view' => ['View service requisitions', 'both', [...self::SRD, ...self::SHIP], null],
        ],
        'Planned maintenance (PMS)' => [
            'pms.view' => ['View PMS', 'both', [...self::SRD, ...self::SUPERINTENDENTS, ...self::SHIP], null],
            'pms.edit' => ['Edit components, jobs, readings and parts', 'both', ['super-admin', ...self::SHIP_OFFICERS], 'pms.view'],
            'pms.delete' => ['Delete components, readings and parts', 'office', ['super-admin'], 'pms.view'],
            'pms.approve' => ['Approve completed jobs', 'office', [...self::SRD, ...self::SUPERINTENDENTS], 'pms.view'],
            'pms.lists' => ['Manage PMS lists (locations, job types and so on)', 'office', ['super-admin'], 'pms.view'],
        ],
        'Administration' => [
            'users.view' => ['View users, correct name and email', 'office', ['super-admin', 'gm-srd'], null],
            'trash.use' => ['View trash and restore', 'office', ['super-admin', 'gm-srd'], null],
            'trash.delete' => ['Delete permanently (vessels: Superadmin only)', 'office', ['super-admin', 'gm-srd'], 'trash.use'],
        ],
    ];

    /**
     * Built-in roles that act on requisitions must be able to open them, or a
     * requisition could be left waiting for someone who cannot see it.
     */
    private const LOCKED = [
        'requisitions.view' => ['gm-srd', ...self::SRD_OFFICERS, ...self::SUPERINTENDENTS, ...self::SSM, ...self::SHIP_OFFICERS],
        'service_requisitions.view' => ['gm-srd', ...self::SRD_OFFICERS, ...self::SHIP_OFFICERS],
    ];

    /** @return array<string, array{0: string, 1: string, 2: list<string>, 3: ?string}> */
    private static function entries(): array
    {
        return array_merge(...array_values(self::MODULES));
    }

    private static function sideOf(string $department): string
    {
        return $department === 'ship' ? 'ship' : 'office';
    }

    /**
     * What a role of this department can be given, grouped for the screen.
     *
     * @return array<string, array<string, array{label: string, requires: ?string}>>
     */
    public static function modulesFor(string $department): array
    {
        $modules = [];
        foreach (self::MODULES as $module => $entries) {
            foreach ($entries as $key => [$label, $side, , $requires]) {
                if ($side === 'both' || $side === self::sideOf($department)) {
                    $modules[$module][$key] = ['label' => $label, 'requires' => $requires];
                }
            }
        }

        return $modules;
    }

    /** @return list<string> */
    public static function keysFor(string $department): array
    {
        return array_keys(array_merge(...array_values(self::modulesFor($department))));
    }

    /** @return list<string> what a built-in role starts with, and is reset to */
    public static function defaultsFor(string $code): array
    {
        return array_keys(array_filter(self::entries(), fn ($entry) => in_array($code, $entry[2], true)));
    }

    /** @return list<string> what this role always keeps */
    public static function lockedFor(string $code): array
    {
        return array_keys(array_filter(self::LOCKED, fn ($codes) => in_array($code, $codes, true)));
    }

    public static function label(string $key): string
    {
        return self::entries()[$key][0] ?? $key;
    }

    /**
     * The permission set as it is stored: only what the department may have,
     * plus what the role always keeps and what each permission depends on, in
     * catalog order.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function normalise(string $code, string $department, array $keys): array
    {
        $allowed = self::keysFor($department);
        $keys = array_merge(array_intersect($keys, $allowed), self::lockedFor($code));
        foreach ($keys as $key) {
            if ($requires = self::entries()[$key][3]) {
                $keys[] = $requires;
            }
        }

        return array_values(array_intersect($allowed, $keys));
    }
}
