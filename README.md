# Kanbai

Internal Kanban / sprint management application (intranet only).

- Backend: Symfony 8.1 (PHP >= 8.4), Doctrine ORM + Migrations, PostgreSQL 16.
- Frontend: Vue 3 + TypeScript SPA built with Vite, in `frontend/`.
- Architecture and conventions: [`docs/architecture.md`](docs/architecture.md).
- JSON API reference (endpoints, data models, errors): [`docs/api.md`](docs/api.md).
- MCP server for AI agents (tools, authentication, agent configuration): [`docs/mcp.md`](docs/mcp.md).
- Command-line client `kanbai` (npm, `cli/`) over the MCP server, for agents with a shell: [`docs/cli.md`](docs/cli.md).
- Intranet deployment: [`docs/deployment.md`](docs/deployment.md).
- Functional specification: [`Kanbai.md`](Kanbai.md).

## Prerequisites

- PHP 8.4+ with `pdo_pgsql`, `ctype`, `iconv`, `intl`
- Composer 2
- [Symfony CLI](https://symfony.com/download)
- Docker + Docker Compose (for the PostgreSQL database)
- Node.js 22+ and npm

## Local start

```bash
# 1. Database: PostgreSQL 16, exposed on host port 5433 (see compose.override.yaml)
docker compose up -d database

# 2. Backend dependencies
composer install

# 3. Databases + migrations (dev and test)
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
php bin/console doctrine:database:create --if-not-exists --env=test
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test

# 4. Backend server (https://127.0.0.1:8000)
symfony serve -d

# 5. Frontend dev server (http://localhost:5173, proxies /api to the Symfony server)
cd frontend
npm install
npm run dev
```

Set `DEFAULT_URI` in `.env.local` to the dev frontend URL
(`DEFAULT_URI=http://localhost:5173`): `PublicUrlGenerator` uses it to build the
invitation and password reset links sent by email. The committed default
(`http://localhost`) points to a host where nothing listens in dev.

Open http://localhost:5173: it shows the login screen, then the backlog once
logged in. `/api` is proxied to Symfony, and reloading a deep route (e.g.
`/backlog`) is served by Vite's SPA fallback.

Alternatively run `npm run build` in `frontend/`: the SPA is emitted into
`public/build/` and served by Symfony itself at https://127.0.0.1:8000/.

The tracked `.env` holds placeholders only (no secret, no default password).
Create your local, git-ignored files before the first run:

```bash
# .env.local (dev): real values, never committed
APP_SECRET=<php -r "echo bin2hex(random_bytes(16));">
MCP_TOKEN_ENCRYPTION_KEY=<php -r "echo bin2hex(random_bytes(32));">
DATABASE_URL="postgresql://app:<password>@127.0.0.1:5433/app?serverVersion=16&charset=utf8"
POSTGRES_PASSWORD=<password>   # read by compose.yaml (also export it, or use docker compose --env-file .env --env-file .env.local up)

# .env.test.local (test env): its own APP_SECRET and MCP_TOKEN_ENCRYPTION_KEY (generate them the same way),
# and DATABASE_URL if it differs
```

`DATABASE_URL` must use the same password as the compose database
(`postgresql://app:<password>@127.0.0.1:5433/app`). `bin/test-backup.sh` reads the
password from `KANBAI_DB_PASSWORD`. Override anything local in
`.env.local` (git-ignored), never in `.env`. If the Symfony server is not on
`https://127.0.0.1:8000`, set `VITE_API_PROXY_TARGET` in `frontend/.env.local`.

### First account

Every account is normally created through an invitation, which requires a
session: on a fresh install, create the first one from the console. The password
(at least 12 characters) is never accepted as an argument.

```bash
# Interactive: the password is asked as a hidden question
bin/console app:developer:create alice@example.test Alice

# Non-interactive: the password is read on standard input
printf '%s' "$PW" | bin/console app:developer:create alice@example.test Alice --password-stdin
```

Then log in from http://localhost:5173 and invite the others.

### Demo data (seed)

`src/DataFixtures/AppFixtures.php` fills the dev database with a demo dataset, through
the same use cases as the application. It **empties the database first** (every table
mapped by Doctrine, your own account included), so it can be replayed at any time to
get back to a known state:

```bash
bin/console doctrine:fixtures:load --no-interaction
```

- Accounts: `alice`, `bruno`, `chloe`, `david`, `emma` and `fabien` (deactivated)
  `@kanbai.test`, password `kanbai-demo1`.
- Team "Régalien" (Alice, Bruno, Chloé): a closed sprint, an active sprint with tasks
  in every status (one blocked), and a backlog of ready and not ready tasks.
- Team "Plateforme" (David, Emma, Alice): a backlog only, to start a first sprint.
- An archived team and an archived project.

Once the load succeeds, the stored files (attachments, avatars: `KANBAI_STORAGE_DIR`)
that the database no longer references are deleted (`App\EventListener\SeedStorageCleanupListener`).
A failed load, a declined confirmation or a `--dry-run` deletes nothing. Stop the application first: a file being uploaded at that
moment has no row yet and would be deleted.

### Emails in dev

`.env` sets `MAILER_DSN=null://null`: emails (invitations, ...) are dropped. To
see them, run a Mailpit and point `.env.local` at it:

```bash
docker run -p 8025:8025 -p 1025:1025 axllent/mailpit
# .env.local
MAILER_DSN=smtp://localhost:1025
```

The Mailpit UI is on http://localhost:8025.

## Schema changes

Always through Doctrine migrations:

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

Never use `doctrine:schema:update`.

## Tests

```bash
# PHP (Unit, Integration, Functional) - requires the database container to be up
php bin/phpunit
php bin/phpunit tests/Functional/Health   # a single directory

# Frontend (Vitest + Vue Test Utils + jsdom)
cd frontend
npm test
npm run type-check
```

Each PHP test runs inside a transaction rolled back at the end
(`dama/doctrine-test-bundle`), so tests never leak data. The test database is
`app_test` (Doctrine appends `_test` to the database name in the test env).

`tests/Integration/Infrastructure/BackupSecretsTest.php` runs `bin/backup.sh` and
`bin/restore.sh` with a POSIX `sh`. It finds `sh` on the PATH or, on Windows, in the
usual Git for Windows locations (`C:\Program Files\Git\usr\bin`, next to `git.exe`), and is
skipped only when no `sh` exists. To run it alone (PowerShell):

```powershell
php bin/phpunit tests/Integration/Infrastructure/BackupSecretsTest.php
# with Git for Windows elsewhere: $env:PATH = "<git>\usr\bin;$env:PATH" first
```

The full backup/restore round trip against PostgreSQL is `sh bin/test-backup.sh`
(see `docs/deployment.md`, "Restore test").

### Running tests in parallel

Several agents or developers may run the suite at the same time on one machine. A plain
`php bin/phpunit` uses the **shared** test environment (database `app_test`, storage
`var/storage_test`, cache `var/cache/test`): two concurrent runs there step on each other.
Each concurrent run must use its own token through `bin/test.ps1` (PowerShell 7):

```powershell
# Creates app_test_a1 if needed, migrates it, then runs php bin/phpunit with the remaining args
pwsh bin/test.ps1 -Token _a1
pwsh bin/test.ps1 -Token _a1 --fail-on-risky tests/Functional/Health

# Cleanup when done: drops app_test_a1, removes var/storage_test_a1 and var/cache/test_a1
pwsh bin/test.ps1 -Token _a1 -Drop
```

- The token sets the env var `TEST_TOKEN` (ParaTest convention), which suffixes the test
  database (`dbname_suffix` in `config/packages/doctrine.yaml`), the storage dir
  (`kanbai.storage_dir`, `when@test` in `config/services.yaml`) and the cache dir
  (`App\Kernel::getCacheDir()`). Logs (`var/log/test.log`) stay shared.
- Token format: `^[A-Za-z0-9_]{1,20}$`, conventionally `_` + a short id (`_a1`, `_agent2`).
  The script prefixes a missing `_` (`-Token a1` = `-Token _a1`); an invalid token makes
  the script and the kernel fail. Use one distinct token per agent and keep it for the
  whole session (the database is migrated again on each run, which is quick when up to date).
- The script propagates the phpunit exit code. Without `-Token` it runs the shared environment.
- **One migration generator at a time**: `make:migration` diffs the entities against the
  shared **dev** database (`app`), not the token's test database, and `doctrine:migrations:migrate`
  (dev) changes it for everyone. Only one agent at a time may create/run dev migrations;
  the others only pick up committed migrations (applied to their test database by `bin/test.ps1`).

### End-to-end tests (Playwright)

A small Playwright suite (`frontend/e2e/`) runs the main journeys in Chromium against the
real backend: team, members, type, project and task (project autocompletion); two approvals
up to « Ready for work »; sprint start; status change from a Kanban card menu; blocking then
unblocking with « M'assigner »; sprint closing up to « Sprints clôturés ». It is not part of
`npm test`.

Prerequisites: PowerShell 7 (`pwsh`), PHP and the database container (as for the PHP tests),
`npm ci` in `frontend/`, and once per machine the browser: `npx playwright install chromium`.

```powershell
cd frontend
npm run e2e                                   # token _e2e, port 8123

# From the project root, with options (other token / port, reuse public/build, Playwright args)
pwsh bin/e2e.ps1 -Token _e2e2 -Port 8124
pwsh bin/e2e.ps1 -SkipBuild --headed
```

Demo video: `frontend/e2e-demo/demo.spec.ts` walks through every section of the application
(teams, types, projects, developers, backlog with rich text, reordering, task detail, approvals,
sprint start, Kanban, blocking, filters, sprint closing, closed sprints, meeting report, account,
invitation) with captions, in one recorded page. Same setup, other config:

```powershell
pwsh bin/e2e.ps1 -Token _demo -Port 8124 --config playwright.demo.config.ts
```

The video is written to `frontend/demo-results/video/` (a screenshot per caption in
`frontend/demo-results/frames/`), git-ignored.

`bin/e2e.ps1` creates and migrates an isolated database (`app_test_e2e`, as `bin/test.ps1`;
a leftover one is dropped first), creates the three accounts of the scenarios with
`app:developer:create --password-stdin`, builds the SPA (`npm run build`), starts
`php -d variables_order=EGPCS -S localhost:8123 -t public` with `APP_ENV=test`, `APP_DEBUG=0`
and `TEST_TOKEN` (without `variables_order=EGPCS` the built-in server ignores them and uses
the dev database), then runs `npx playwright test`. Whatever the outcome, it then stops the
server and runs `bin/test.ps1 -Token <token> -Drop` (database, storage and cache dirs). It
exits with the Playwright exit code. The token and port can also be set with the
`E2E_TEST_TOKEN` and `E2E_PORT` env vars. It takes about 3 minutes, most of it in the
built-in server, which serves one request at a time. On failure, screenshots and traces are
in `frontend/test-results/` (`npx playwright show-trace <trace.zip>`), the server output in
`var/log/e2e<token>-server*.log`.

CLI (`cli/`, see [`docs/cli.md`](docs/cli.md)): `cd cli && npm test && npm run type-check`; integration
suite against a real server: `pwsh bin/cli-e2e.ps1`.

Useful checks: `php bin/console lint:container`, `php bin/console lint:yaml config/`,
`php bin/console lint:twig templates/`, `php bin/console debug:router`.
