# Role and permission test: 17 December 2026

Every role's menu, pages, buttons and record access match its permissions. No role can open or do anything it is not allowed to. Four smaller points need a decision or a small fix (see Findings).

## How it was tested

- **Where:** local copy (`bsc_local`, http://127.0.0.1:8000), cloud mode, role settings as saved on the Roles page.
- **Accounts:** one test account per role, 17 built-in roles plus the custom role `custom-satff`, made by `database/seeders/RoleTestUsersSeeder.php` (`qa.<role>@test.local`; ship accounts on MT BANGLAR AGRADOOT). The seeder runs only with `APP_ENV=local`.
- **Method:** each account signed in through the normal login page, then:
  1. read the sidebar, the module switch and the PMS menu;
  2. opened all 83 pages that take no ID and compared the result with the permission each route requires;
  3. checked which add, edit, delete, deactivate, restore and approve buttons are actually visible (present and not hidden by the page's own rules);
  4. opened requisitions, service requisitions, PMS jobs, components, job definitions, attachments and drafts of its own vessel and of another vessel;
  5. sent 23 delete, approve, reject, restore and switch-off actions with a record that does not exist, and the role switch-off and PMS approve with real records for roles without the permission.
- **Data:** read-only. The action tests used a missing record or were refused, so no record changed.

## Results

| Check | Checks run | Result |
| --- | --- | --- |
| Menu shows exactly the pages the role may open | 18 roles × 17 main pages | All match |
| Menu link opens (no 403) | Every link of every role | All open |
| Page refuses roles without the permission | 18 roles × 83 pages | All match |
| Buttons visible only with the permission | 504 | All match |
| Ship users kept to their own vessel | 18 roles × 9 record types | All refuse the other vessel (403) |
| Actions refused without the permission | 18 roles × 23 actions | All refused (403) |

Office roles see every vessel's records; ship roles see only their own vessel; SSM roles have no PMS and no service requisitions, as set in the permission catalog.

## Menu by role

| Menu item | Super Admin | GM (SRD) | DGM (SRD) | AGM (SRD) | AM (SRD) | Supt (SRD) | Tech Supt | Marine Supt | DGM (SSM) | AGM (SSM) | AM (SSM) | Supt (SSM) | Master | Chief Eng | Chief Off | 2nd Eng | Operator | custom-satff |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Certificates | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · |
| Surveys | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · |
| Vessels | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · | · | · |
| Service Equipment List | ✓ | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Categories | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · | · | · |
| Item Requisitions | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Service Requisitions | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Add Requisition | · | · | · | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | · | ✓ |
| Add Service Requisition | · | · | · | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | · | ✓ |
| Delivered Requisition | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Received Requisition | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Current Stock | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Movements Report | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Stock Report | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · |
| Catalog Import | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Update Stock | · | · | · | · | · | · | · | · | · | · | · | · | ✓ | · | ✓ | ✓ | · | · |
| Consumption Log | · | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Users | ✓ | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Trash | ✓ | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| Certificate Categories | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Budget Groups | ✓ | · | · | · | · | · | · | · | · | · | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| Roles | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |
| PMS module | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | · | · | · | · | ✓ | ✓ | ✓ | ✓ | ✓ | · |
| PMS › Master Data | ✓ | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · | · |

`·` = not shown. Super Admin and custom roles get one fleet-wide list per module instead of the step-by-step requisition queues.

## Findings

| # | Finding | Kind | Suggested action |
| --- | --- | --- | --- |
| 1 | A draft requisition can be opened and edited by any raiser on the same vessel. A Chief Officer (Deck) or the custom role can open a Second Engineer's Engine draft. The code does this on purpose ("by the vessel that started it") | Decision | Confirm it is wanted, or limit drafts to the person who started them, or to the same department |
| 2 | GM (SRD) has "Manage requisition categories" ticked, which is not a built-in default. It was given on the Roles page | Check | Confirm it was intended |
| 3 | Trash: "Restore" with a record that does not exist gives a server error (500) instead of "not found" | Bug, minor | Make restore answer 404 |
| 4 | The Operator's Dashboard link opens Pending Requisitions; the Operator has no dashboard of its own | Behaviour | Leave, or give the Operator the ship dashboard |
| 5 | Service "My Approvals" route lets every role with service requisition access through, then the page refuses non-SRD roles (403). It is not in their menu | Tidy-up | Optional: guard the route itself |

Not covered: the vessel-server mode (only cloud mode was run here), and the approval workflow itself (who approves at each step), which the automated tests cover.

## Run it again

```bash
php artisan db:seed --class=RoleTestUsersSeeder
```

The automated security tests (203 passed) run with `php artisan test tests/Feature/Security`.
