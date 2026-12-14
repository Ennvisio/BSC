# Vessel bootstrap: design note (PD-08)

**Status:** design for review. Nothing built. Nothing committed.
**Date:** 2026-12-01. **Branch:** `feature/offline-sync`.

## 1. Purpose

A new vessel server must start with that vessel's data, so that right after
installing the server and the crew PCs:

- the vessel's crew can sign in;
- they see their catalogue, stock, PMS, requisitions, certificates and
  surveys;
- normal sync then carries on from exactly that point, with nothing missed
  and nothing duplicated.

Today this is not possible. The Windows shakedown (Checkpoint 13,
2026-11-30) installed a server for vessel 2 on an empty database and tried to
fill it by sync alone. It needed hand-made fixes, recorded in section 10.

### Decisions

| | Decision | Source |
|---|---|---|
| **Approved** | A bootstrap tool is required: a vessel starts with its own data and then works alone | ADR-001 principle 5 (PD-08, partly resolved) |
| **Approved** | It is the next piece of work, and it covers all of the vessel's data, including PMS and the catalogue (the requirement above) | Owner, 2026-12-01 |
| **Approved** | Start with this design note, for review before any code | Owner, 2026-12-01 |
| **Approved** | Q1: the package holds **everything** the vessel has | Owner, 2026-12-02 |
| **Approved** | Q2: **both** download from the cloud and a file (USB) | Owner, 2026-12-02 |
| **Approved** | Q3: exporting a vessel **also marks it offline-enabled** | Owner, 2026-12-02 |
| **Approved** | Q4: the vessel particulars tables and `item_imports` are **included** in the package | Owner, 2026-12-02 |
| **Approved** | Q5: row bases keep a **fingerprint** of the password hash, not the hash (PD-37 item 2), for the bootstrap and normal sync | Owner, 2026-12-02 |
| **Approved** | Q6: the export runs **over SSH** (artisan command) | Owner, 2026-12-02 |
| Open | Q4, second part: whether the particulars tables then get a sync rule, and who maintains them (Recommended: office-maintained, sent down). Until decided they come on board once and do not sync afterwards, as today. | |

Everything else in this note is **Recommended** (Claude's proposal).

## 2. Why sync alone cannot fill a new vessel

Checked in the code and confirmed on Windows:

| Problem | Where in the code | Seen in the shakedown |
|---|---|---|
| A vessel receives only cloud changes made after it was registered | `sync:register-node` advances the pull position (`SyncRegisterNode`) | First sync received 0 changes |
| A row arriving by sync gets the next free local id. The vessel's own `vessels` row then has the wrong id (1, not 2), and every vessel-scoped row is refused | `VesselSide::checkScope`: "This vessels row would belong to vessel 1" | Vessel row failed; roles waited; nobody could sign in |
| Three migrations pre-fill lists on install, with the cloud's names and codes but other sync identities. Sync refuses to merge them (`natural_key`) | `create_currencies_table`, `add_kind_to_budget_groups_table`, `create_certificate_categories_table`, and `add_is_catalog_to_categories_table` (via the model) | 78 changes failed |
| A row's sync identity cannot be changed once stored | Update trigger: `sync_uuid = COALESCE(OLD.sync_uuid, ...)` (`TriggerBuilder`) | Re-labelling the pre-filled rows had no effect |
| Vessel-owned records only travel up. A vessel's existing PMS, stock history and equipment on the cloud can never come down | `direction => up` for class C tables (`config/sync.php`) | Vessel's PMS absent on board |
| Some vessel data is in no sync module, or has no sync rule at all | `vessel_surveys` (rule, no module); `vessel_particulars`, `boilers`, `dimensions`, `engines`, `framework_descriptions`, `item_imports` (no rule) | Surveys 0 on board |
| Production's database differs from the migrations | `items.impa_code`: `integer` in the migration, `varchar(155)` in production (`ennvisio_srd.sql`) | All 90,892 items failed |

The design principle follows from this: **the vessel must start as an exact
copy of its part of the cloud, with the same ids and the same sync
identities**, plus the stream position the copy was taken at.

## 3. Overview

```
 CLOUD                                         VESSEL SERVER (new, empty)
 navisuite:vessel-export <id>                  installer: "Load vessel data"
   1. stream position P (before the copy)        A. migrate (as today)
   2. consistent read of the vessel's rows       B. checks: fresh, same schema
   3. package: rows by table, manifest,          C. empty the pre-filled lists
      checksums, encrypted for that vessel       D. insert every row as is
   4. row bases for this vessel's node              (ids, sync_uuid, version)
   5. vessel marked offline-enabled              E. pull position = P,
        |                                           row bases, files wanted
        |  download over HTTPS (node token)      F. triggers, services
        +---- or a file on USB --------------->  G. sync continues from P
```

## 4. The package

### 4.1 What goes in

**Rule (Recommended):** exactly the rows the cloud's pull would send to this
vessel, the same scope the sync server already applies (`RowScope`,
`config/sync.php` `vessel` expressions). One rule for both, so the
bootstrap and sync can never disagree about what a vessel holds.

| Class | Tables (examples) | Rows exported |
|---|---|---|
| A, fleet-wide | currencies, ranks, categories, certificates, surveys, PMS lists | All |
| A', vessel-scoped | `vessels`, `roles`, `users` | This vessel's row; its crew; shore users (names only, see 4.3) |
| B, co-authored | items, item groups, manufacturers, budget groups, certificate categories | All |
| C, vessel-owned | `vessel_items` (catalogue links and stock), stock imports, consumptions, movements, equipment, all PMS tables | This vessel's rows |
| D, requisitions | orders and their parts; service requisitions and their parts | This vessel's rows |
| E, co-authored vessel records | `vessel_certificates`, `vessel_certificate_copies`, `vessel_surveys` | This vessel's rows |
| F, files | `attachments` and its link tables | Rows for this vessel's records; the files themselves follow by file sync (4.4) |

Example sizes from the shakedown (vessel 2): items 90,892; item groups
8,855; catalogue links 59,671. PMS, requisitions and certificates were not
measured.

### 4.2 Each row as stored

Every exported row keeps:

- its **primary key** (`id`). The vessel's database is empty, so cloud ids
  never collide, and the vessel's own row keeps its id (2), which every
  vessel-scoped check relies on;
- its **`sync_uuid`** (or `id` for the three PMS tables with UUID keys) and
  **`sync_version`**;
- every column the vessel has, as stored on the cloud: not converted to
  sync format, so no reference needs looking up during the import;
- the **local columns** sync never sends, because a new vessel starts from
  the cloud's values: `vessel_items.stock_qty` (the stock on board) and
  `items.item_key` (each item's identity). Only a sensitive local column
  stays behind (`users.remember_token`, one server's sign-in token).
  Generated columns are left out: the database computes them.

### 4.3 Credentials

- This vessel's crew: the password hash as stored on the cloud, so the crew
  signs in with their usual passwords from the first minute.
- Shore users: the same fixed placeholder hash sync already sends
  (`users` `redact.password` in `config/sync.php`), so they cannot sign in
  on board.
- `remember_token` and other local-only columns: left out.
- The package therefore holds password hashes. It is encrypted (4.5) and
  never written to a log.

### 4.4 Files

Rows with file columns (attachments, user photos and signatures, certificate
copies: `config/sync.php` `files.columns`) are recorded on the vessel with
`FileIndex::reconcile(...)` as wanted from the cloud. The normal file
transfer (`FileTransfer`, at most `SYNC_FILES_MAX_BYTES` per cycle) then
fetches them after installation. The package itself carries no files, which
keeps it small enough to download.

### 4.5 Format and protection

- One `.navisuite-vessel` file: a zip with
  - `manifest.json`: vessel id and name, node id, stream position P, cloud
    release, the list of migrations the cloud has run (schema version),
    per-table row counts, SHA-256 of every part, export time and user;
  - one compressed JSON-lines file per table.
- **Encrypted** with a key derived from the vessel's sync token, so only
  that vessel's server, which holds the token, can open it. A lost USB stick
  then exposes nothing.
- Checked as a whole (SHA-256) before anything is imported.

## 5. Export on the cloud

Command (Recommended; an office button can follow later):

    php artisan navisuite:vessel-export <vessel id> [--output=<file>]

Steps:

1. **Checks.** The vessel has an active node (`sync:register-node`); the
   cloud is in cloud mode with change capture installed; the vessel's tables
   are enabled (`SYNC_TABLES`).
2. **Position first.** Number the outbox (`OutboxSequencer::sequence()`)
   and record its end, P, **before** reading any row. A change made while
   the export runs is then in the package and also in the stream after P.
   The vessel receives it twice, and the second is recognised as unchanged
   (the same rule that makes `sync:resend` safe). Taking P after the read
   could miss a change, so the order matters.
3. **Consistent read.** All rows read in one read-only transaction
   (`START TRANSACTION WITH CONSISTENT SNAPSHOT`), so the package is one
   moment in time.
4. **Row bases.** For this vessel's node, record each exported row of the
   column-merged tables as agreed (`RowBases::remember`), so the first
   change made to a requisition on either side merges correctly.
5. **Cloud pull position.** Set this node's pull position to P
   (`SyncCursors`).
6. **Offline mark.** Mark the vessel offline-enabled
   (`navisuite:vessel-offline`), so office users stop changing the vessel's
   own records on the cloud from that moment (Recommended; decision in 9).
7. **Log** the export (who, when, P, counts) in the sync log.

## 6. Import on the vessel

Command, also run by the installer:

    artisan.cmd navisuite:vessel-import [<file> | --download]

`--download` fetches the package from the cloud over HTTPS with the node id
and token already configured. A new node-authenticated route is needed,
for example `GET /api/sync/v1/bootstrap`, resumable like file downloads.

Steps:

1. **Fresh server only.** Refused unless the server has none of its own
   records yet: no local outbox events, no pull position, no vessel-owned
   rows. This is what makes the import safe to run, and the only state it
   is allowed in.
2. **Same vessel and node.** The manifest's vessel id equals
   `APP_VESSEL_ID`, and its node id equals `SYNC_NODE_ID`.
3. **Same schema.** The manifest's migration list equals the server's.
   Every exported column exists on the server with a compatible type.
   Otherwise refused before anything changes (this is the `impa_code` case;
   see 7.1).
4. **Sync paused.** A "bootstrap in progress" mark in the sync state;
   `sync:work` waits while it is set.
5. **Empty the pre-filled lists.** Remove the rows the migrations created in
   the exported tables (currencies, categories, budget groups, certificate
   categories), with change capture off (`SyncContext::withoutCapture`).
6. **Insert every row as is**, table by table in reference order, in batches
   of a few thousand rows, with change capture off: nothing is recorded or
   sent back to the cloud.
7. **Positions and bases.** The vessel's pull position = P
   (`SyncCursors::advance`); row bases for the cloud node, as in 5.4.
8. **Files.** Every file column recorded as wanted from the cloud (4.4).
9. **Verify.** Row counts per table equal the manifest; the vessel's own row
   exists with its id; at least one crew account with a ship role.
10. **Done.** The mark is cleared, change capture installed as today, the
    services start, and the next sync pulls from P.

**If anything fails**, the import stops and leaves the mark set. Running it
again empties every exported table and starts over: the server is still
fresh by definition, so this cannot lose anyone's work. It reports what
failed in plain words.

## 7. Changes needed alongside

### 7.1 Database structure must match production

The import's schema check (6.3) stops a mismatch safely, but each
difference also needs fixing at its source.

**Comparison done 2026-12-01.** Compared, column by column:

- the cloud: the test site's structure-only export (`siclfhsq_offline_bsc`,
  MariaDB 11.4.13), which is production's structure as copied to the test
  site, plus this branch's migrations;
- a new vessel: all 105 migrations run into an empty MySQL 8.4.13 database.

What the two servers only write differently was set aside: integer display
widths, `current_timestamp()`, charset and collation clauses, and JSON (a
checked `longtext` on MariaDB, `json` on MySQL).

Result: **76 tables on both sides, none missing. 8 column differences:**

| Table.column | Cloud | New vessel | Effect | Recommended |
|---|---|---|---|---|
| `items.impa_code` | `varchar(155) NOT NULL` | `int` | **Blocks the bootstrap**: the cloud has values such as `-`, which MySQL refuses. Seen in the shakedown (90,892 items failed). | **Built:** `2026_12_02_100000_align_items_impa_code_with_production` (does nothing where the column is already text). Tests: `AlignItemsImpaCodeMigrationTest` (4) |
| `orders.created_by` | `int NOT NULL` | `varchar(191)` (the 2019 migration says `string`) | Cloud to vessel works (numbers fit in text). Vessel to cloud works while the app writes user ids. Changed by hand on production, like `impa_code`. | Not needed for the bootstrap, so left as is for now (smallest change). A later aligning migration is recommended |
| `orders.created_by_role` | `varchar(255) NOT NULL`, no default | `varchar(191) NOT NULL`, default `''` | None for existing values (role names are short) | Leave |
| `roles.user_type` | `varchar(150)` | `varchar(191)` | None (the vessel is wider) | Leave |
| `order_form_part_edits.edited_at` | default `current_timestamp` | no default | None: MariaDB adds that default by itself; the app always sets the value | Leave |
| `pms_components.unique_scope` | `varchar(191)` | `varchar(36)` | None: a generated column, computed by the database and never copied | Leave |

(The two other lines in the raw report were JSON columns, equivalent on both.)

The aligning migrations are **new and additive**, named so the owner can
refuse them (for example `..._align_items_impa_code_with_production`), and
change a column only where it differs, so they do nothing on the cloud.
No existing migration is changed.

**Caveat.** The cloud side is production as copied to the test site. A
structure-only export taken directly from production later confirms
nothing changed since; the same comparison script
(`E:\navisuite-build\schema-compare\compare.php`, outside the repository)
reruns it in a minute.

**Also found:** the cloud host runs **MariaDB 11.4**, and the vessels run
**MySQL 8.4**. The sync engine and change capture worked on both in the
shakedown. The bootstrap moves rows, not SQL dumps, so the two servers'
dump formats do not matter to it (relevant to PD-07).

### 7.2 Sync modules

- `vessel_surveys` into a module (Recommended: the one holding
  `vessel_certificates`). It already has a sync rule; it is only missing
  from every module.
- The five vessel particulars tables and `item_imports` have no sync rule.
  Decision in 9.

### 7.3 Installer

- A new wizard step, **Load vessel data**: *Download from the cloud*
  (default when the cloud address and node credentials are given),
  *From a file*, or *None* (an empty server, for tests only, clearly
  labelled).
- Silent install: `[server] VesselData=download | <file> | none` in the
  answer file.
- The finish page and `last-result.ini` report the vessel name, the number
  of records loaded and the stream position.

### 7.4 Retry in saved batches

`sync:retry` now applies up to 100,000 changes in one transaction
(`SyncMaintenance::retry`, limit 100000). On a 4 GB PC that did not finish.
Change it to saved batches (as the shakedown's batch script did), with
progress shown. Not needed by the bootstrap itself, but needed to repair a
server.

## 8. Tests (required before the build is accepted)

PHP, with the MySQL tests on (`SYNC_MYSQL_TEST_*`), so the triggers are real:

| Test | Passes when |
|---|---|
| Round trip | Export vessel A from a seeded cloud, import into a fresh vessel database: every row, id, `sync_uuid` and `sync_version` equal; other vessels' rows absent |
| Pre-filled lists | Currencies, categories, budget groups, certificate categories on the vessel are exactly the cloud's after the import |
| No echo | After the import, the vessel's outbox holds nothing to send |
| Continues from P | A change made on the cloud after P arrives at the first pull; a change made during the export arrives once and is recognised as unchanged |
| Sign-in | A crew member of the vessel signs in on the vessel server with the cloud password; a shore user cannot |
| Requisition merge | A requisition changed on both sides after the bootstrap merges by column (bases present) |
| Files | File columns are recorded as wanted; the file sync fetches them |
| Refusals | Not fresh; another vessel's package; another node's package; schema mismatch; damaged or altered package; wrong key: each refused with nothing changed |
| Restart | An import stopped half way and run again gives the same result as one clean run |
| Size | A package the size of vessel 2's (about 160,000 rows) imports within an agreed time on a 4 GB PC |

On Windows: repeat the Checkpoint 13 shakedown with the new installers:
install, load vessel data, sign in, see catalogue and PMS, create a
requisition, see it on the cloud. **No hand-made fixes.**

## 9. Questions for the owner

| # | Question | Recommended |
|---|---|---|
| Q1 | How much history: everything the vessel has, or only recent records (for example open requisitions and the last N years)? | Everything. Files follow by sync and are limited per cycle, so the package stays small |
| Q2 | Download, USB file, or both? | Both: download by default, file for ships with no usable link at installation |
| Q3 | Should exporting a vessel also mark it offline-enabled (office stops editing its own records on the cloud)? | Yes, in the same step, after a confirmation, because from that moment the vessel's server is in charge |
| Q4 | The vessel particulars tables (`vessel_particulars`, `boilers`, `dimensions`, `engines`, `framework_descriptions`) and `item_imports` have no sync rule. Include them in the package once, and who maintains them afterwards? | Include them in the package. Then give them a sync rule: office-maintained, sent down (like `vessels`). Owner to confirm who maintains them |
| Q5 | Password hashes are stored in `sync_row_bases` (PD-37 item 2): `users` merges by column (`ChangeApplier::rememberBase`, `mergesColumns`), so its base holds the `password` hash. The bootstrap would write a base for every exported crew member (5.4, 6.7). | Store a one-way fingerprint (SHA-256) of the hash in the base instead of the hash. The column-by-column decision works as before (only the side that changed the password wins, no conflict), and no hash is kept in `sync_row_bases`. Fix it in the same piece of work, for normal sync too. (Leaving the column out of the base would also work, but every password change on board would then be logged as a conflict.) |
| Q6 | Who may run the export: super-admin only, over SSH, or also an office button? | Command first (super-admin over SSH); a super-admin-only button later |

## 10. Shakedown record (what the test server needed by hand)

For the record; none of this is part of the product. All on the test site and
the test vessel server only.

| Hand fix | Replaced by |
|---|---|
| `sync:resend` of master data, in the wrong order at first (`roles` before `users`) | The package (4) |
| Vessel 2 inserted under id 2 (`vessel-test-fix.php`) | Ids kept as is (4.2) |
| Pre-filled lists removed (`vessel-test-fix-2.php`) | Step 6.5 |
| `items.impa_code` changed to `VARCHAR(155)` on the vessel | Migration (7.1) and the schema check (6.3) |
| `users` resent without `--vessel` for shore users | Shore users in the package (4.3) |
| Waiting changes retried in batches (`vessel-test-retry-batches.php`) | Not needed after a bootstrap; `sync:retry` in batches (7.4) |
| `vessel_items` resent after enabling the modules on the cloud | The package (4.1) |

## 11. Build progress

| Step | Status (2026-12-02) | Tests |
|---|---|---|
| 7.1 `items.impa_code` aligned with production | **Built.** `2026_12_02_100000_align_items_impa_code_with_production` | `AlignItemsImpaCodeMigrationTest` (4), SQLite. MySQL 8.4 run still to do |
| Q5 / PD-37 item 2: fingerprints in row bases | **Built.** `SensitiveValues::fingerprint`, `RowBases::remember/offer`, `ChangeApplier::mergeColumns`; existing bases converted by `2026_12_02_110000_fingerprint_sensitive_values_in_sync_row_bases` | `RowBasesFingerprintTest` (3). A mutation check (fingerprint comparison removed) makes the merge test fail: the office's newer change would overwrite a password changed on board |
| Full PHP suite after both | 655 tests: 627 passed, 18 skipped (MySQL tests, no `_test` database set), 10 failed: the same 10 Windows-only test failures as before, none new | |
| MySQL tests on Windows | **First run on Windows:** a throwaway MySQL 8.4.13 with a `navisuite_test` database. The 17 existing MySQL tests pass; the migrations (with `impa_code`) run on MySQL | |
| 5 Export | **Built.** `php artisan navisuite:vessel-export <id> [--output] [--force]` (`NaviSuiteVesselExport`), `App\Sync\Bootstrap\VesselExporter`, `VesselPackage` (format, AES-256-GCM per part, key from the node's token hash, signed manifest), `PartWriter` (gzipped JSON lines, 20,000 rows a part). Same row choice as the cloud's pull (scope, redaction, attachments' strict scope and carried rows) plus the vessel's up-only records and the Q4 tables; file grants; row bases with fingerprints; cloud position set to P; vessel marked offline (Q3) | `VesselExportTest` (8, SQLite): scope, other vessel excluded, office passwords redacted, crew can sign in, local columns, up-only records, wrong key and changed manifest refused, position and bases, offline mark, refusal without a node, the command (asks, never prints the token). `VesselExportMySqlTest` (1, MySQL 8.4): 2,500 items across export pages, `impa_code` `-`, users scoped by role, stock |
| Full PHP suite after the export | 664 tests: 635 passed, 19 skipped, the same 10 Windows-only failures. With the MySQL settings: all 18 MySQL tests pass | |
| 6 Import | **Built.** `artisan.cmd navisuite:vessel-import <file>` or `--download` (`NaviSuiteVesselImport`), `App\Sync\Bootstrap\VesselImporter`: every check before any change (vessel, node, signed manifest, same migrations, every column present, fresh server); sync paused while loading and after a failed load (`SyncAgent::cycle`, `bootstrap` state, sync lock); tables emptied and loaded as is with change capture and foreign-key checks off; row bases, pull position P, files wanted; counts and the vessel's own record verified. A stopped load leaves sync paused; running it again starts the load over | `VesselImportRoundTripTest` (10, SQLite): fresh vessel loads and syncs both ways with no conflicts or failures; the install's pre-filled lists replaced by the cloud's; everything delivered again finds nothing to change; files wanted and granted; refused: a server with data, another vessel, another node, another release; a damaged package stops, sync stays paused, a second run completes. `VesselExportMySqlTest` extended (MySQL 8.4): export, then a fresh vessel database built by the real migrations (with their own pre-filled lists), loaded: 2,500 items, stock, crew sign-in, currencies replaced, nothing sent back, foreign-key checks on again, new records numbered after the cloud's ids and captured |
| Q2 download | **Built.** Cloud: `GET /api/sync/v1/bootstrap` (`SyncBootstrapController`, node-authenticated): the newest package exported for the calling node, in pieces of up to 8 MB (byte ranges, SHA-256 per piece). Vessel: `VesselPackageDownloader` (4 MB pieces), continues a broken download where it stopped, starts over if a newer package was exported | Download in pieces and load; a link dropped at the third piece: the second run fetches only the missing pieces; the message when nothing was exported, and nothing left behind |
| Full PHP suite after the import | 674 tests: 645 passed, 19 skipped, the same 10 Windows-only failures. With the MySQL settings: all 18 MySQL tests pass | |
| 7.3 Installer step | **Built.** Wizard page **Vessel data** after the connection page (`NaviSuite-Server.nsi`): *Download it from the office* (default when the address and node are given, greyed out otherwise), *From a file* (with Browse), *None* (tests only, asks to confirm). Answer file: `[server] VesselData=download / <file> / none` (`answers.example.ini`); empty: download when `[sync]` is filled in, otherwise none. `setup-server.ps1` checks it before anything changes (download without the office settings, a missing file, together with `ImportSqlDump`: refused). `install-server.ps1 -VesselData` loads it right after `migrate` and the triggers, before any service exists. A failed load does not stop the installation: sync stays paused (`navisuite:vessel-import --first-install`), the finish page says what to run, and "Vessel data: loaded / not loaded" is shown | `VesselImportRoundTripTest`: the installer's first load with nothing exported yet fails, sync stays paused and receives nothing; after the export the same command loads and sync works; the option never pauses a server that has data. `InstallerConsistencyTest` (9) passes. The wizard compiles with NSIS 3.04 in `-WX` mode (warnings are errors). Not run on Windows yet |
| Full PHP suite after the installer step | 676 tests: 647 passed, 19 skipped, the same 10 Windows-only failures | |
| 7.2 `vessel_surveys` module | **Built.** `config/sync.php`: `vessel_surveys` added to the `requisitions` module next to `vessel_certificates` (PD-17). It had a rule but was in no module, so it never synced | `VesselSurveySyncTest` (3). A mutation check (the line removed) makes 2 of the 3 fail |
| 7.4 Batched retry | **Built.** `sync:retry` applies waiting changes in committed batches of 1,000, oldest first, with progress ("Applied N so far."); passes repeat (at most 10) while they make progress, so a change waiting for a later one is caught by the next pass. Finished batches stay if the run is stopped. `InboxProcessor::retryBatch`, `SyncMaintenance::retry`, `SyncRetry` | `SyncRetryInBatchesTest` (3): 25 changes in batches of 10 with progress; a child stored before its parent, applied by the second pass; the command's output. `SyncMaintenanceTest` and `DeletionSyncTest` still pass |
| Full PHP suite after 7.2 and 7.4 | 682 tests: 653 passed, 19 skipped, the same 10 Windows-only failures. MySQL tests not run this time (the throwaway MySQL was stopped) | |

Nothing committed.

## 12. Out of scope

- The cloud security fixes (Checkpoint 11), PD-13 (before `@requisitions`
  goes on a real ship), backup checksums and test restores, code signing
  (C8-2). Each is still required before a real ship.
- Rebuilding a vessel that already has its own unsent records. The
  bootstrap only runs on a fresh server; recovering a vessel from backup
  stays in `docs/disaster-recovery.md`. A later step can use the same
  package to rebuild a vessel whose server was lost (C7-5).
- Any change to production. Nothing here is deployed without the owner's
  approval and a passing test suite.
