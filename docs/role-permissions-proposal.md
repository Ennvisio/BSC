# Dynamic roles and permissions: list for review

Written 2026-12-13 for the project owner. Steps 1 (tables and Roles page), 2
(menus, pages and the user form) and 3 (sending roles to ships) were built on
2026-12-13, so **what is saved on the Roles page takes effect in the office at
once, and on a ship at its next sync**. Step 3 has been tested between two test
servers, not yet on a real vessel server. Section 8 (a new ship role raising
requisitions) was built the same day.
The security gap in section 5 was fixed on 2026-12-13.
The "today" columns were read from the code on `feature/offline-sync`.

## 1. Approved (owner, 2026-12-13)

1. New roles control **menus and pages** first. Approving requisitions
   through a new role ("acts as") comes later, if it is needed.
2. The super admin can change the **built-in roles** as well as new ones.
3. Each user has **one role**.
4. New roles can be made for **both office staff and ship crew**.
5. The **permission list in section 3** is right.
6. The vessel and trash gap in section 5 is fixed now, not with dynamic roles.
7. A new ship role can be given **raising requisitions**, item and service,
   for Deck or Engine (section 8).

The rest of this document is **recommended**, not approved.

## 2. How it would work

- The super admin opens a new Roles page, creates a role, chooses Office
  (SRD or SSM) or Ship, and ticks permissions.
- The menu shows only what the role is allowed to open. The server checks the
  same permission, so typing the address does not get around it.
- The 17 built-in roles start with exactly the access they have today.
- A built-in role can be edited, but not deleted or renamed in the system. A
  "Reset to default" button restores its original access.
- Ship roles always see **their own vessel only**. Office roles see the fleet.
- Every change to a role is recorded: who, when, and what changed.

## 3. Permission list

Short names used below:

| Short name | Roles |
|---|---|
| SA | Super admin |
| GM | GM (SRD) |
| SRD officers | DGM, AGM, AM and Superintendent (SRD) |
| TS/MS | Technical and Marine Superintendent |
| SSM | DGM, AGM, AM and Superintendent (SSM) |
| Ship | Master, Chief Engineer, Chief Officer, Second Engineer, Operator |
| All office | SA, GM, SRD officers, TS/MS, SSM |

"Ship role?" says whether the permission can be given to a ship role.

### Fleet records

| Permission | Who has it today | Ship role? |
|---|---|---|
| View certificates | All office, Master, Chief Engineer | Yes |
| Add and edit certificates | All office, Master, Chief Engineer | Yes |
| Delete certificates | All office | **Never** |
| View surveys | All office, Master, Chief Engineer | Yes |
| Add and edit surveys | All office, Master, Chief Engineer | Yes |
| Delete surveys | All office | **Never** |
| View vessels | All office (menu) | No |
| Add and edit vessels | SA, GM | No |
| Deactivate or delete vessels | SA | **Never** |
| View equipment list | SA, Ship | Yes |
| Add, edit and upload equipment | SA, Ship | Yes |
| Delete equipment | SA | **Never** |

### Reference lists

| Permission | Who has it today | Ship role? |
|---|---|---|
| View requisition categories | All office (menu) | No |
| Manage requisition categories | SA | No |
| View, add and edit certificate categories | All office, Ship | Yes |
| Delete certificate categories | All office | **Never** |
| View, add and edit budget groups | SA, Ship | Yes |
| Delete budget groups | SA | **Never** |

### Inventory and stock

| Permission | Who has it today | Ship role? |
|---|---|---|
| View current stock and movements | SA, GM, SRD officers, SSM, Ship | Yes |
| View stock report | SA, GM, SRD officers, SSM, Master, Chief Engineer | Yes |
| Import catalog and add items | Everyone signed in | Yes |
| Edit catalog items | Everyone signed in | Yes |
| Delete catalog items | All office | **Never** |
| Update vessel stock | Master, Chief Officer, Second Engineer | Ship only |
| Log consumption | Chief Officer, Second Engineer | Ship only |
| View consumption log | Ship | Ship only |

Exporting and printing follow the matching "view" permission.

### Requisitions

| Permission | Who has it today | Ship role? |
|---|---|---|
| View item requisitions | All office, Ship | Yes |
| View service requisitions | SA, GM, SRD officers, Ship (menu) | Yes |
| Raise item requisitions, for Deck or Engine | Chief Officer, Second Engineer (fixed) | New ship roles only |
| Raise service requisitions, for Deck or Engine | Chief Officer, Second Engineer (fixed) | New ship roles only |

Raising is explained in section 8. Approving and the rest are in section 4.

### Planned maintenance (PMS)

| Permission | Who has it today | Ship role? |
|---|---|---|
| View PMS | SA, GM, SRD officers, TS/MS, Ship | Yes |
| Edit components, jobs, readings and parts | SA, Master, Chief Engineer, Chief Officer, Second Engineer | Yes |
| Delete components, readings and parts | SA | **Never** |
| Approve completed jobs | SA, GM, SRD officers, TS/MS | No |
| Manage PMS lists (locations, job types and so on) | SA | No |

### Administration

| Permission | Who has it today | Ship role? |
|---|---|---|
| View users, correct name and email | SA, GM (menu) | No |
| View trash and restore | SA, GM | No |
| Delete permanently | SA, GM (vessels: SA only) | **Never** |

The dashboard, own profile and own password stay available to everyone.

## 4. Not tickable

These stay fixed in the system, whatever is ticked on the Roles page.

| Fixed rule | Reason |
|---|---|
| Approving, delegating, rejecting and procurement of requisitions belong to the built-in roles | The approval order is written into the code. A role edit must not be able to leave a requisition with nobody to approve it. |
| Ship roles never delete anything | ADR-006, approved |
| Only SA creates users, changes a user's role or vessel, blocks users and sets passwords | ADR-004 and PD-71, approved |
| Only SA manages roles and permissions | Otherwise someone could give themselves access |
| SA itself cannot be edited | The super admin must not be able to lock everyone out |
| Ship roles never see another vessel | Data separation between vessels |

Two things follow from this:

- A new role cannot approve until "acts as" is built. A new ship role can raise,
  and confirm receipt of what it raised, when given the permission in section 8.
- If an approver's built-in role loses "View item requisitions", they could not
  reach their own approvals. The Roles page must refuse that change.

## 5. Security gap, fixed 2026-12-13

Some actions checked only that the person was signed in. The menu hid them,
but a direct request to the address was accepted. The server now checks:

| Action | Before | Now |
|---|---|---|
| Add a vessel or edit its details | Any signed-in user | SA, GM |
| Open the trash, restore records | Any signed-in user | SA, GM |
| Delete permanently from the trash | Any office user | SA, GM; a vessel only by SA |
| Deactivate, activate or delete a vessel | Any office user | SA |

The vessel and trash pages show only the buttons the role may use.

Step 2 also closed these, so that the server matches the list in section 3:

| Page | Before | Now |
|---|---|---|
| Users list, correcting a name or email | Any office user, by its address | SA, GM |
| A super admin's account | Any office user, by its address | SA only |
| Vessels list and vessel details | Ship users too, by address | All office |
| Requisition categories | Ship users too, by address | All office |
| Service requisitions | SSM and TS/MS too, by address | SA, GM, SRD officers, Ship |
| Old requisition search (`/search/order`) | Ship users could search every vessel | Ship users: own vessel only |

## 6. Offline vessels

- Roles and permissions are changed in the office only, and sent down to ships.
- A change reaches a ship at its next sync. Until then the ship uses the old
  permissions.
- A ship must receive a new role before any user who has that role.
- Ship servers need the updated software before new roles are used on them.
  Until a ship has connected once with it, the user form refuses to give its
  crew a new role. Built-in roles can always be given.
- A ship gets every role the first time it connects after the update, and a new
  ship gets them in its vessel package.

## 7. Build order

| Step | Work | Rough estimate |
|---|---|---|
| 1 (built) | New tables, built-in roles loaded with today's access, Roles page | 3 to 5 days |
| 2 (built) | Menu, buttons and server checks on every page; new roles in the user form | 5 to 8 days |
| 3 (built) | Sync to ships | 4 to 6 days, less the buttons and role comparison done in step 2 |
| Built | New ship roles raise requisitions (section 8) | |
| Later | "Acts as" for approvals | 3 to 5 days |

All storage is in new tables. No existing migration is changed.

How step 1 is stored:

- `role_definitions` has one row per role. Its permissions are a list inside
  that row, so a role always changes, and later syncs, as a whole.
- `role_definition_changes` records who changed a role, when, and what.
- The list of permissions and the defaults are in
  `app/Support/PermissionCatalog.php`.
- The old `roles` table (one row per user) is unchanged. `role_definitions.code`
  is the value it stores.
- Custom roles are switched off, not deleted, and only when no user has them.

How step 2 works:

- `app/Support/Access.php` turns a user's role into permissions, once per
  request. Routes check it through `permission:` in `routes/web.php`, and views
  through `@permitted`. A test fails if a new route has no rule.
- If the new tables are missing, built-in roles keep their default access and
  any other role gets none.
- A new role lands on a page of requisition counts, for the kinds it may view.
  A role that views no requisitions gets links to what it may open instead. Its requisition lists
  are view only, unless section 8 applies: the whole fleet for an office role,
  its own vessel for a ship role.
- Two things stay tied to built-in roles: the approval workflow, and the Master
  editing a stock figure directly in Browse Catalog.

How step 3 works:

- `role_definitions` is a "down" table in `config/sync.php`, part of `@master`:
  the office sends it and ships only receive it. The change history stays in
  the office.
- Every server adds the built-in roles itself. Migration
  `2026_12_13_110000_add_sync_columns_to_role_definitions_table.php` gives each
  one the same id everywhere, so they are matched and not added twice.
- `app/Sync/RoleDelivery.php` decides whether a ship's server can take new
  roles, from the release it reported when it last connected.

To put it into use, on the cloud first and then on each ship:

1. `php artisan migrate`
2. `php artisan sync:triggers install` (the Windows update script does both)
3. `SYNC_TABLES` must include `@master` on the cloud, as it does in the vessel
   template. If `@master` is already on, nothing needs changing.

## 8. New ship roles that raise requisitions

On the Roles page a new ship role can be given "Raise item requisitions",
"Raise service requisitions" or both, and then one side:

| Side | Takes the place of | Who approves first |
|---|---|---|
| Deck | Chief Officer | Master |
| Engine | Second Engineer | Chief Engineer |

After that the office steps are the same for every requisition.

- Built-in roles cannot be given or lose this: Chief Officer and Second Engineer
  always raise, and no other built-in role does.
- The requisition keeps the new role's own name. The side is kept by which
  column of the approval record the raiser signed, so changing the role's side
  later does not move requisitions already sent.
- The role that raised it confirms receipt, and may reject at that point, as
  the Chief Officer and Second Engineer do.
- The Master confirms receipt instead if the role is switched off, loses the
  permission, or has no active user left on the vessel, so that a delivery is
  never stuck (approved by the owner, 2026-12-13).
- Its requisition lists and home page counts hold only what its own role raised
  on its vessel. Users who share the role share those lists. A new ship role
  that only views sees its whole vessel.
- With "Raise item requisitions", and the PMS permissions, the role can also
  raise a requisition from a PMS job's parts.
- It needs no new table or migration. The rules are in
  `app/Support/RequisitionRaiser.php`.
- A ship's server needs this version of the software before such a role can
  raise on board.
