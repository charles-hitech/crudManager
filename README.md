# SyncCare

A Laravel 12 application (organised as modules under [Modules/](Modules/)) for multi-company administration: users and roles, companies (each with its own database), menus, modes, dashboard and analytics, logs, and system settings. The former ERPLY and Shopify integrations have been removed.

Stack: Laravel 12, PHP 8.2, MySQL, Vue 3 + Inertia + Vite + Tailwind.
## Modules

Each piece of functionality lives in its own module under [Modules/](Modules/): `Core`, `Auth`, `UserManagement`, `Company`, `Dashboard`, `Settings`, `MenuManagement`, `ModeManagement`, `SyncCore` (logs only). Each module registers itself through its service provider listed in [bootstrap/providers.php](bootstrap/providers.php).

## Quick start: running the project for the first time

Pick **one** of the two ways. Option A (Docker) needs nothing installed except Docker; Option B uses your own PHP/Node/MySQL (e.g. Laragon).

### Option A: Docker (recommended)

1. **Install Docker Desktop** ([docker.com](https://www.docker.com/products/docker-desktop/)). On Windows use the WSL2 backend. Start it and wait until it shows *running*. Check:
   ```bash
   docker --version
   docker compose version
   ```
2. **Get the code** and open a terminal (Git Bash, WSL, or PowerShell) in the project folder:
   ```bash
   git clone <repo-url> syncCare
   cd syncCare
   ```
3. **Free the ports** `8000` (app), `8080` (websocket) and `3307` (MySQL). Stop anything else using them.
4. **Start everything with one command:**
   ```bash
   ./setup.sh local          # Windows PowerShell: .\setup.ps1 local
   ```
   The first run downloads images, installs Composer packages and builds the frontend, so it takes about 5-15 minutes. Later runs are fast. The script also creates the database, runs the migrations and seeds the default data.
5. **Open the app** at <http://localhost:8000> and log in with **`admin@example.com`** / **`Admin@1234`**. Change the password straight away.
6. **Check it is healthy** (optional):
   ```bash
   docker compose --env-file .env.docker ps
   ```
   `app` should be *healthy*, and `queue`, `scheduler`, `reverb` and `db` should be *running*.

If something fails, read the log and fix or report the error:
```bash
docker compose --env-file .env.docker logs app
```

Everyday commands:

| Task | Command |
|---|---|
| Start again / apply code changes | `./setup.sh local` |
| Stop | `docker compose --env-file .env.docker down` |
| Stop and wipe the database | `docker compose --env-file .env.docker down -v` |
| Run artisan | `docker compose --env-file .env.docker exec app php artisan <command>` |
| Live logs | `docker compose --env-file .env.docker logs -f` |

For a production server see [Docker](#docker-details-and-production-server) below.

### Option B: Manual (PHP, Node and MySQL installed)

Requirements: PHP ^8.2 (`pdo_mysql`, `mbstring`, `openssl`, `curl`, `zip`), Composer 2, Node.js + npm, MySQL (no sqlite fallback). On Windows, [Laragon](https://laragon.org) provides all of them.

1. Clone and install dependencies:
   ```bash
   git clone <repo-url> syncCare
   cd syncCare
   composer install
   npm install
   ```
2. Create the environment file and app key:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
3. Create the database (MySQL running):
   ```bash
   mysql -u root -e "CREATE DATABASE system_manager CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   ```
4. Edit `.env`: set `DB_DATABASE=system_manager`, `DB_USERNAME`, `DB_PASSWORD` (see the table below).
5. Create the tables and the default data:
   ```bash
   php artisan migrate
   php artisan db:seed
   ```
6. Start the app (server, queue, logs and Vite together):
   ```bash
   composer run dev
   ```
   Also run `php artisan schedule:work` in another terminal for the scheduled maintenance jobs.
7. Open <http://localhost:8000> and log in with **`admin@example.com`** / **`Admin@1234`**. Change the password.

After every `git pull`, run `composer install`, `npm install` and `php artisan migrate`.

## Environment (`.env`)

| Key | Notes |
|---|---|
| `APP_URL` | e.g. `http://localhost:8000` |
| `DB_CONNECTION` / `DB_HOST` / `DB_PORT` | `mysql`, `127.0.0.1`, `3306` |
| `DB_DATABASE` | the **central** database name (create it first) |
| `DB_USERNAME` / `DB_PASSWORD` | the MySQL user for the application database |
| `APP_TIMEZONE` | default `Australia/Sydney` |
| `CRON_ACCESS_KEY` | secret for the cron URL API (any long random string) |
| `SESSION_DRIVER`, `QUEUE_CONNECTION`, `CACHE_STORE` | `database` (tables come from the migrations) |

Integration credentials are no longer used. Remaining settings (push, Reverb, backups, etc.) are managed in **Settings** after login.

## Docker (details and production server)

One command runs everything (app, queue worker, scheduler, Reverb, MySQL). No local PHP/Node/MySQL needed.

```bash
./setup.sh local                 # development  -> http://localhost:8000
./setup.sh server app.example.com   # production   -> http://app.example.com:8000
```

On Windows PowerShell use `.\setup.ps1 local` (server mode: run `./setup.sh server <domain>` on the Linux server).

- Migrations and the first-time seed run automatically. Login: `admin@example.com` / `Admin@1234` (change it).
- Settings live in `.env.docker` (created by the script; `server` mode generates random DB/Reverb secrets). Defaults are in [.env.docker.example](.env.docker.example). It is separate from your normal `.env`.
- `server` mode adds [docker-compose.prod.yml](docker-compose.prod.yml): auto-restart, debug off, MySQL not exposed. Put nginx/Caddy with HTTPS in front if needed.
- `VITE_REVERB_*` are baked in at build time; re-run the script after changing them. Re-running is safe (no reseed).
- Plain equivalent: `docker compose --env-file .env.docker up --build -d`
- Artisan: `docker compose --env-file .env.docker exec app php artisan <command>`
- Stop: `docker compose --env-file .env.docker down` (add `-v` to wipe the database)

### Scheduler (required for maintenance jobs)

Maintenance jobs (log clean-up, DB backup, security scan) are scheduled in [routes/console.php](routes/console.php). Locally run `php artisan schedule:work`; on a server add:

```cron
* * * * * cd /path-to-project && php artisan schedule:run >> /dev/null 2>&1
```

Run a job by hand, e.g. `php artisan db:backup`.

## Changing the database schema

**Always use migrations. Never alter tables by hand in a shared or production database.**

- Module tables: `php artisan make:migration <name> --path=Modules/<Module>/database/migrations`.
- Large tables (activity and sync logs): adding a column or index can lock the table, so do it in a quiet period.
- After pulling: `php artisan migrate`.

### Schema change from the UI (System Monitor > Migrations & schema)

System super admin + master PIN, only while the migrations switch is on. The UI never runs `ALTER` itself; it produces a migration file and "Run migrations" applies it.

- **Local** (`SCHEMA_WRITE_FILES` true, the default outside production): "Create migration file" writes it to `database/migrations` (and `database/migrations/tenant` for tenant tables). Then `git add`, commit, push.
- **Server** (production, or `SCHEMA_WRITE_FILES=false`): a server has no `.git`, so nothing is written. "Get GitHub links" returns GitHub "new file" links with the migration pre-filled; commit it on `staging`/`live` (or a branch + PR) with your own GitHub login, deploy, then run it from the same page. No GitHub token is stored on the server.
- **Create new table** (central database only): an `id` plus the columns you list (and optional timestamps / soft deletes). Later add column / index works on it automatically: the table name is read from the migration file name `*_ui_create_table_<name>.php`. Tenant tables stay a developer migration (they must also be listed in `config/tenancy.php`).
- Env: `SCHEMA_WRITE_FILES`, `SCHEMA_GITHUB_REPO` (default `HiTechValley/syncCare`); branches are listed in `config/ui_columns.php`.
- Every step is in the Activity Logs (`/logs?category=schema`).

### Killing a database process (System Monitor > Database)

A system super admin can stop a running query or close a sleeping connection from the Running processes table (master PIN + confirm dialog). Only connections of this application's own MySQL user can be killed, never the connection serving the page. Every kill (also refused or failed ones) is in the Activity Logs: `/logs?category=database`.

## Project layout

- Backend per module: `app/Http/Controllers`, `app/Services`, `app/Models`, `routes/web.php`, `database/migrations`.
- Frontend per module: `Modules/<Name>/resources/js/Pages/...`, used as `Inertia::render('<Module>::<Path>')`. Shared pieces are in `resources/js` (`Components/AppLayout.vue`, `composables/useConfirm.js` for confirm dialogs).
- Super admin is `User::isSuperAdmin()`. Page access uses the `menu:<menu_key>,read|write` middleware.

### Adding a menu item

1. Add a migration that inserts a row into `menu_items` (copy `Modules/Settings/database/migrations/2026_11_24_100000_add_system_monitor_menu_item.php`).
2. Add the route with `middleware(['auth', 'menu:<menu_key>,read'])`.
3. Super-admin-only page: add the key to `MenuAccessService::SUPER_ONLY`, `SidebarComposer::ALWAYS_FOR_SUPER` and `CompanyController::SUPER_ONLY`, and check `isSuperAdmin()` in the controller.
4. Create the controller and the Vue page.

## Testing

Tests need a separate MySQL database. Create a `.env.testing` (not committed) pointing at a test database, create it, then:

```bash
php artisan test
```

## Troubleshooting

| Problem | Fix |
|---|---|
| `SQLSTATE[HY000] [1049] Unknown database` | create the database and check `DB_DATABASE` |
| Blank page / missing styles | run `npm run dev` or `npm run build` |
| New menu not visible | `php artisan migrate`, log in as super admin, `php artisan optimize:clear` |
| Scheduled jobs do not run | the scheduler is not running |
| 403 on a page | the role needs that menu permission (some pages are super admin only) |

## Built with

[Laravel](https://laravel.com).

## Adding a module

Create `Modules/<Name>/` (`app/`, `routes/`, `database/migrations`, `resources/`), copy a service provider from an existing module, add the PSR-4 lines (`Modules\<Name>\` → `Modules/<Name>/app/`) to [composer.json](composer.json), list the provider in [bootstrap/providers.php](bootstrap/providers.php), then run `composer dump-autoload`. `module_path()` lives in [app/Support/helpers.php](app/Support/helpers.php).
