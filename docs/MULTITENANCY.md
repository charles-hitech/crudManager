# Multi-Tenancy Guide: Database-per-Company

Audience: project developers (Laravel 11, modules under Modules/).

> **Status: hidden.** The Settings toggle, company database screens, `/companies/database` route and `tenant:*` commands are only available when `TENANCY_VISIBLE=true` is set in `.env` (see `config/tenancy.php`). While hidden, the `multitenancy_enabled` setting must stay off and everything uses the central database. This guide is internal and not linked from the README.

## 1. Goal
Today one database (`erply_to_shopify`) holds every company's data, separated by a `company_id` column and `CompanyScope`. The goal is **one database per company**: when a request arrives, identify the company and switch the DB connection to that company's database.

## 2. Design

| Layer | Contents |
|---|---|
| **central** DB (default connection) | users, roles, companies, company_user, menu_items, menu_role_permissions, company_menus, modes, app_settings, sessions, cache, jobs |
| **tenant** DB (one per company) | settings, sync_log, sync_state, api_payloads, activity_log, `*_mappings`, `erply_*`, `shopify_*`, warehouses, product_stocks, product_recipe_components |

### Why users, roles and permissions stay in the central database
- One user can belong to many companies and switch between them (`company_user`, `users.current_company_id`). That only works with one central user table.
- Login happens before the company is known; `IdentifyTenant` needs the logged-in user to pick the tenant database.
- Roles, menus and permissions are the same for every company. Keeping them central avoids repeating migrations and seeding in every tenant database.
- The system super admin can see and manage all companies from one place.

Rules that follow from this:
- Tenant tables must not have database foreign keys to `users` (different database). Store `user_id` as a plain column, like `activity_log` does.
- Every model uses exactly one of `BelongsToCompany` (tenant database) or `UsesCentralConnection` (central database).

Approach: custom, lightweight (no tenancy package). The existing `CurrentCompany` service and its `runAs()` already decide "which company am I working in"; we only add the connection switch.

## 3. How identification works
| Request type | How the company is found | Where the switch happens |
|---|---|---|
| Web (logged in user) | `CurrentCompany::id()` (session / `users.current_company_id` / first company) | `App\Http\Middleware\IdentifyTenant` (first in the web stack) |
| Cron URL API | access key -> company (`CronJobs::companyForKey`) | `VerifyCronApiKey` -> `CurrentCompany::runAs()` |
| Artisan / scheduler | `--company=ID` | `CurrentCompany::runAs()/force()` |
| Future | `companies.domain` / subdomain | not built yet |

All paths end in `Modules\Core\Tenancy\TenantManager::connectById()`.

## 4. Phase A (implemented): foundation, zero behaviour change
- `config/database.php`: new `tenant` connection (database filled in at runtime).
- `companies` columns: `db_name`, `db_host`, `db_username`, `db_password` (encrypted), `db_ready` (migration `2026_11_23_000000_add_database_fields_to_companies`).
- `TenantManager` (`connect`, `connectById`, `run`, `disconnect`, `connectionName`). **While `db_ready = false` it does nothing**: `connectionName()` returns `null` and everything keeps using the default connection (one PDO connection, same transactions as before).
- Traits: `UsesTenantConnection` (included by `BelongsToCompany`, so the ~24 company-scoped models switch with no edits) and `UsesCentralConnection` (User, Role, Company, Mode, MenuItem, MenuRolePermission, AppSetting).
- `CompanyDB::table()` uses `TenantManager::connectionName()`.
- Companies page: editable **Database name** (default `tenant_<slug>`, locked once ready) and a Ready / Not created badge.

`company_id` scoping is untouched, so existing data and queries behave exactly as before.

## 5. Phase B (implemented): the tenant database can be created and managed
- **Tenant tables**: listed in `config/tenancy.php` (26 tables). `company_id` is kept on them on purpose so `CompanyScope` / `CompanyDB` keep working and rows can be copied as they are (differs from the first idea of dropping it).
- **Baseline schema**: `php artisan tenant:dump-schema` writes `database/schema/tenant-baseline.sql` from the shared database (foreign keys to `companies` removed, keys between tenant tables kept). Re-run it only when the baseline must change; the file is committed.
- **Later schema changes** to tenant tables go in `database/migrations/tenant/` and are applied per company by `tenant:migrate`. While the shared database still holds tenant tables, also add the same change as a normal module migration.
- **Commands**
  - `tenant:create {company} [--activate]`: create the database, load the baseline, run tenant migrations (safe to repeat).
  - `tenant:migrate [--company=]`: run tenant migrations on every created company database.
  - `tenant:activate {company} [--off] [--force]`: start / stop using the company's own database.
- **Activation guard**: `tenant:activate` and the "Start using it" button refuse while the company still has rows in the shared database (they would vanish from the app). Move the data first (Phase C).
- **Companies page** (system super admin): Create database, Test connection, Run migrations, Start using it / Back to shared database; status badge Not created / Created, not in use / Ready (in use).
- **Raw queries**: tenant tables were already read and written through `CompanyDB` / models, so they follow the connection automatically. The remaining spots were fixed to use the active connection: transactions (Settings, Shopify settings, Mode reset) via `TenantManager::connection()->transaction()`, `Schema::hasTable` checks via `TenantManager::schema()`, and `Company::activeChildren()`.
- **Scheduler** (`routes/console.php`) is unchanged: every event already runs inside `CurrentCompany::runAs()`, which now switches the connection. Companies that are not active simply keep using the shared database, so no company stops syncing.
- Sessions, cache, jobs and every central table stay on the default connection. No cross-database joins exist on tenant tables.

## 5b. Still to do in Phase B/C
- Move existing data (Phase C) so companies can be activated.
- Queued jobs (none today) must carry the company id and call `TenantManager::connectById()` in `handle()`.

## 6. Phase C (implemented): move existing data, one company at a time
Order for each company that already has data:
1. **Back up the database.**
2. Put the company **down for maintenance** (Companies page, Danger zone). Web writes and cron stop, so nothing changes mid-copy.
3. `php artisan tenant:create {company}` (or the Create database button).
4. `php artisan tenant:move-data {company}` (or the Move data button). It copies every row with that `company_id` (soft-deleted rows included, ids kept so parent/child rows still match) in one transaction, then checks row count and highest id per table. Any mismatch rolls everything back. Shared rows are **kept**.
5. `php artisan tenant:activate {company}` (or Start using it). Allowed only after a verified move.
6. Bring the company back up and check it in the app.
7. Later, when sure: `php artisan tenant:purge-central {company}` deletes that company's rows from the shared database (asks for confirmation; refuses unless the company uses its own database, the move was verified and every table still matches). Irreversible.

Options: `tenant:move-data --fresh` empties the company database and copies again (a repeat run); `--activate` activates straight after a verified copy; `--skip-down-check` skips the maintenance check (not recommended).

Rolling back before the purge: `tenant:activate {company} --off` returns to the shared database, which still has the old rows. Anything written to the company database after activation is NOT in the shared database, so re-run `tenant:move-data --fresh` only if the shared copy should be replaced... and never copy shared over a company database that has newer data.

## 7. Benefits and costs
Benefits: hard data isolation, per-company backup/restore/delete, smaller tables, a big company can sit on its own server, simpler unique keys.
Costs: migrations run on every database, cross-company reports are harder, more connection management, a one-time data migration.

## 7b. Turning multi-tenancy on / off (no code change)
Super admin: **Settings > General > Multi-tenancy** switch, then Save. Stored as the global app setting `multitenancy_enabled`; `TenantManager::enabled()` is the single gate (a missing row means OFF).
- **OFF**: `connect()` / `connectById()` never switch, so every model, `CompanyDB`, transaction and schema check uses the shared database exactly as before. The Companies page hides the Database name field, status badges, setup buttons and the "Database setup" timeline; company add/update ignore `db_name` (an existing name is kept); the `database` endpoint and the `tenant:*` commands (except `tenant:dump-schema`) refuse to run.
- **ON**: sections 4-6 apply, but only to the companies it was enabled for (second level below).
- **Which companies**: column `companies.tenancy_enabled`. Turning the switch ON opens a modal to tick the companies; later change it with the "Change" link there or the "Own database for this company" switch in Company Edit (super admin). Effective rule = master ON **and** company flag ON: only then do the database options show, `TenantManager::connect()` use its own database, and `create` / `move-data` / `move-back` / `activate` (web and `tenant:*`) run (`TenantProvisioner::assertEligible`). Other companies keep using the shared database untouched. A company already on its own database stays enabled and its switch is locked until it goes back to shared. The migration `2026_11_23_400000_add_tenancy_enabled_to_companies` enables the flag for companies already in use.
- **Turning OFF is blocked** while any company is "Ready (in use)". Use "Back to shared database" on each first, otherwise data written to its own database would seem to disappear.
- The migration `2026_11_23_300000_seed_multitenancy_enabled_setting` seeds the switch ON when a company already uses its own database, else OFF. Run `php artisan migrate` after pulling.

## 8. Verification checklist
1. App boots and behaves as before (login, company switch, a sync command with `--company`); `php artisan test`.
2. Point one company at an empty DB (`db_name`, `db_ready = 1`) and confirm tenant queries use it (Phase B needs its tables created first).
3. Two companies: data created in A is not visible in B (check the databases directly).
4. Cron URL with A's and B's access key writes `sync_log` into the right database.
5. `schedule:list` / `schedule:run` run every ready company against its own database.
