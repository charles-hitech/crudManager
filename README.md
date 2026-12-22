# Crud Manager

A Laravel 12 application (organised as modules under [Modules/](Modules/)) for multi-company administration: users and roles, companies (each with its own database), menus, modes, dashboard and analytics, logs, and system settings.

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
   git clone <repo-url> crudManager
   cd crudManager
   ```
3. **Free the ports** `8000` (app), `8080` (websocket) and `3307` (MySQL). Stop anything else using them.
4. **Start everything with one command:**
   ```bash
   docker compose up --build -d      # same command on Windows, Linux and macOS
   ```
   The first run downloads images, installs Composer packages and builds the frontend, so it takes about 5-15 minutes. Later runs are fast. It also creates the database, runs the migrations and seeds the default data.
5. **Open the app** at <http://localhost:8000> and log in with **`admin@example.com`** / **`Admin@1234`**. Change the password straight away.
6. **Check it is healthy** (optional):
   ```bash
   docker compose ps
   ```
   `app` should be *healthy*, and `queue`, `scheduler`, `reverb` and `db` should be *running*.

If something fails, read the log and fix or report the error:
```bash
docker compose logs app
```

Everyday commands:

| Task | Command |
|---|---|
| Start again / apply code changes | `docker compose up --build -d` |
| Stop | `docker compose down` |
| Stop and wipe the database | `docker compose down -v` |
| Run artisan | `docker compose exec app php artisan <command>` |
| Live logs | `docker compose logs -f` |

For services, troubleshooting and the production server see [Docker](#docker-details-and-production-server) below.

### Option B: Manual (PHP, Node and MySQL installed)

Requirements: PHP ^8.2 (`pdo_mysql`, `mbstring`, `openssl`, `curl`, `zip`), Composer 2, Node.js + npm, MySQL (no sqlite fallback). On Windows, [Laragon](https://laragon.org) provides all of them.

1. Clone and install dependencies:
   ```bash
   git clone <repo-url> crudManager
   cd crudManager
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

One command runs everything (app, queue worker, scheduler, Reverb websocket, MySQL). No local PHP/Node/MySQL needed. The same commands work on Windows, Linux and macOS.

```bash
docker compose up --build -d            # development -> http://localhost:8000 (any OS)
./setup.sh local                        # same, plus a wait-until-healthy check (Git Bash / Linux / macOS)
.\setup.ps1 local                       # same, from Windows PowerShell
./setup.sh server app.example.com       # production  -> http://app.example.com:8000 (run on the Linux server)
```

Prerequisite: Docker Desktop (Windows/macOS) or Docker Engine + the compose plugin (Linux) must be **running**. If you see `failed to connect to the docker API ... dockerDesktopLinuxEngine`, start Docker Desktop and wait until it shows *Engine running*.

### What starts

| Service | What it does | Port |
|---|---|---|
| `app` | web app (PHP built-in server), runs migrations and the first-time seed | 8000 |
| `queue` | `php artisan queue:work` | - |
| `scheduler` | `php artisan schedule:work` (maintenance and cron jobs) | - |
| `reverb` | realtime websocket (`php artisan reverb:start`) | 8080 |
| `db` | MySQL 8.4 (data kept in the `dbdata` volume) | 3307 (host) -> 3306 |

### Commands

| Task | Command |
|---|---|
| Start / apply code changes | `docker compose up --build -d` |
| Check status | `docker compose ps` (`app` and `db` should be *healthy*) |
| Live logs (all / one service) | `docker compose logs -f` / `docker compose logs app` |
| Run artisan | `docker compose exec app php artisan <command>` |
| Open a shell in the app | `docker compose exec app sh` |
| Stop (keep data) | `docker compose down` |
| Stop and wipe the database and storage | `docker compose down -v` |

### Notes

- Migrations and the first-time seed run automatically (once, tracked in `storage/.seeded`). Login: `admin@example.com` / `Admin@1234` (change it).
- The app key is generated once and kept in the `storage` volume (shared by all containers). Set `CRUD_APP_KEY` to provide your own.
- Docker does **not** use your normal `.env`. Optional overrides go in `.env.docker` (copy [.env.docker.example](.env.docker.example)) and use the `CRUD_` prefix, e.g. `CRUD_DB_PASSWORD=change-me`, so they never clash with the Laravel `.env`. All values have defaults.
- `server` mode generates random DB/Reverb secrets into `.env.docker`, and adds [docker-compose.prod.yml](docker-compose.prod.yml): auto-restart, debug off, MySQL not exposed. Put nginx/Caddy with HTTPS in front if needed. With a `.env.docker` use `docker compose --env-file .env.docker <command>`.
- `VITE_REVERB_*` are baked into the frontend at build time: re-run `docker compose up --build -d` after changing the Reverb settings. Re-running is safe (no reseed).
- After a failed first run, run `docker compose down -v` once to remove a half-initialised volume, then start again.

### Troubleshooting

| Problem | Fix |
|---|---|
| `failed to connect to the docker API` | Docker Desktop is not running: start it and wait for *Engine running*. |
| `app` keeps restarting / unhealthy | `docker compose logs app` and read the first error. |
| Port already in use (8000 / 8080 / 3307) | Stop the other program (e.g. `php artisan serve`, Laragon MySQL on 3307) or change the port mapping in `docker-compose.yml`. |
| 500 on the login page after changing settings | `docker compose down -v`, then `docker compose up --build -d`. |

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
- Env: `SCHEMA_WRITE_FILES`, `SCHEMA_GITHUB_REPO` (default `charles-hitech/crudManager`); branches are listed in `config/ui_columns.php`.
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
