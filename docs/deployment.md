# Intranet deployment

Kanbai is reachable only from the company network (intranet / VPN). Do not expose
it on the Internet; restrict access at the network / reverse-proxy level.

## Runtime requirements

- PHP 8.4+ (FPM) with `pdo_pgsql`, `intl`, `ctype`, `iconv`, OPcache; `date.timezone = UTC`.
- A web server (Nginx/Apache) with document root `public/`, serving existing files
  directly and forwarding everything else to `public/index.php`.
- PostgreSQL 16.
- Node.js 22+ on the build machine only (not needed at runtime).

## Environment variables

Set them as real environment variables (web server / systemd / container), or in
`.env.local` on the server, then compile with `composer dump-env prod`.
Never commit them.

| Variable | Example | Notes |
| --- | --- | --- |
| `APP_ENV` | `prod` | |
| `APP_DEBUG` | `0` | |
| `APP_SECRET` | random 32+ chars | secret |
| `DATABASE_URL` | `postgresql://kanbai:***@db.intranet:5432/kanbai?serverVersion=16&charset=utf8` | secret |
| `DEFAULT_URI` | `https://kanbai.intranet.example` | URL generation in CLI, and **base of every link sent by email** (invitations, password reset; `App\Service\Url\PublicUrlGenerator`): must be the public URL of the SPA as users reach it. Email links never use the request's Host header |
| `MAILER_DSN` | `smtp://smtp.intranet:25` | invitations / password reset (dev default `null://null`: nothing is sent) |
| `MAILER_FROM` | `"Kanbai <kanbai@intranet.example>"` | sender (`From` header) of every application email (`framework.mailer.headers`) |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | queue of the `async` transport (emails) |
| `LOCK_DSN` | `flock` | `symfony/lock` store (e.g. serializes concurrent invitations to the same email). `flock` only works with a single PHP server; with several, use a shared store such as `postgresql+advisory://kanbai:***@db.intranet:5432/kanbai` |
| `MCP_TOKEN_ENCRYPTION_KEY` | 64 hex chars | secret: key (32 bytes, hex) encrypting the developers' MCP tokens at rest. Generate with `php -r "echo bin2hex(random_bytes(32));"`. The value in `.env` is a dev-only default and **must** be overridden in production. Back it up with the database: if it is lost or changed, stored tokens can no longer be displayed (they must be regenerated) |
| `TRUSTED_PROXIES` | `10.0.0.5,192.168.1.0/24` | comma-separated IPs/CIDRs of the reverse proxies allowed to set `X-Forwarded-For/Proto/Host/Port` (`framework.trusted_proxies`). Empty (default): none trusted. **Required behind a reverse proxy that terminates TLS**: without it the app sees plain HTTP, so the session cookie is sent without the `Secure` attribute (`cookie_secure: auto`), and every client appears with the proxy IP, which defeats the per-IP rate limiting (login throttling, password reset). List only the proxies' own addresses, **never** a broad range (`0.0.0.0/0`, a whole LAN) and never `REMOTE_ADDR` unless the app is reachable only through the proxy: if the app is exposed directly, any client could forge these headers and its IP |
| `KANBAI_STORAGE_DIR` | `/var/lib/kanbai/files` | absolute path of the attachment/image files (container parameter `kanbai.storage_dir`), **outside** `public/`, writable by PHP, created on first upload if missing. Dev default `var/storage`; in the test env the parameter ignores this variable and is `var/storage_test` + `TEST_TOKEN` (wiped by the tests, see README "Running tests in parallel"). **Back it up together with the database** (TASK 076): rows without files, or files without rows, are both data loss |

Secrets can alternatively be stored in the Symfony secrets vault
(`php bin/console secrets:set APP_SECRET --env=prod`); the decryption key
`config/secrets/prod/prod.decrypt.private.php` is git-ignored and must be
deployed separately.

## Release procedure

```bash
# Backend
composer install --no-dev --optimize-autoloader --classmap-authoritative
composer dump-env prod                   # optional: compile env into .env.local.php
php bin/console cache:clear --env=prod

# Frontend: builds the SPA into public/build/ (served by App\Controller\SpaController)
cd frontend && npm ci && npm run build && cd ..

# Database
php bin/console doctrine:migrations:migrate --no-interaction --env=prod
```

## Bootstrapping the first account

Accounts are created through invitations, which need a session: a fresh install
has no account to invite from. Create the first one from the console, after the
migrations:

```bash
# Interactive: hidden password question
php bin/console app:developer:create alice@example.test Alice --env=prod

# Non-interactive (provisioning): password on standard input
printf '%s' "$FIRST_ACCOUNT_PASSWORD" | php bin/console app:developer:create alice@example.test Alice --password-stdin --env=prod
```

The password (at least 12 characters) is never accepted as an argument or an
option: it would appear in the process list. Do not `echo` it on a command line
either; read it from a file or a secret store.

## Emails and the Messenger worker

Password reset emails are sent through Messenger: the
`SendEmailMessage` is routed to the `async` transport (`MESSENGER_TRANSPORT_DSN`,
Doctrine table `messenger_messages`), so an SMTP outage does not fail the HTTP request
and sending is retried (3 times, then the `failed` transport). **A worker must run
permanently in production** (systemd / supervisor, restarted on deploy):

```bash
php bin/console messenger:consume async --time-limit=3600 --env=prod
php bin/console messenger:stop-workers   # on each release, so workers reload the code
php bin/console messenger:failed:show    # inspect emails that could not be sent
```

Password reset requests (`App\Message\RequestPasswordReset`) also go through the `async`
transport: the worker looks the account up, creates the link and sends the email.

Invitation emails do **not** depend on the worker: they are forced onto the `sync`
Messenger transport (header `X-Bus-Transport: sync`) and sent during the request. If SMTP
fails, `POST /api/invitations` answers 503 and the previous invitation link stays valid.

Without a worker, password reset emails stay queued: nothing is sent, the HTTP requests
still succeed, and the messages pile up in `messenger_messages` until a worker starts (they
are then sent, possibly late: reset links expire after their lifetime). A SMTP failure is
not seen by the request; the previous reset link is invalidated once the message is
queued. Monitor the worker and the `failed` transport.

In dev, run the same `messenger:consume
async` command if `MAILER_DSN` points to a real/catch-all SMTP (e.g. Mailpit). In the test
environment the `async` transport is `sync://` (`config/packages/messenger.yaml`): emails
are sent in-process and checked with the mailer assertions.

The SPA shell `public/build/index.html` is returned by Symfony for every non-`/api`
GET route (client-side routing); hashed assets in `public/build/assets/` should be
served by the web server with long-lived cache headers.

## File storage and limits

- Attachments and images are stored in `KANBAI_STORAGE_DIR`, outside the web root,
  and served through the API (access checks). Directory must be writable by PHP.
  Files are named by an opaque random key (`<dir>/<2 first chars>/<key>`); the
  original name, MIME type and size are in the `attachment` table. The database
  and this directory form a single data set: back them up and restore them together.
- No application size limit: any format and any size are accepted by the storage layer.
- Upload limits: align `upload_max_filesize` / `post_max_size` (PHP) and
  `client_max_body_size` (Nginx) with the limit chosen in TASK 029.
- Logs: `var/log/` (Monolog); rotate them, and never log MCP tokens or passwords.
- Sessions: files in `var/share/prod/sessions` (`APP_SHARE_DIR`, Symfony's default
  `session.save_path` since 8.1.12). `var/share/` must be writable by PHP and kept from
  one release to the next: a release that recreates it logs every user out. The first
  release with Symfony 8.1.12 or later logs everyone out once, because sessions used to
  live in `var/cache/prod/sessions`.

## Backups

Scripts: `bin/backup.sh` and `bin/restore.sh` (POSIX `sh`, Linux production host).
They need `pg_dump`, `pg_restore`, `psql` and `sha256sum` on the PATH and read the same
environment variables as the application (`DATABASE_URL`, `KANBAI_STORAGE_DIR`).

### Database password handling

The password in `DATABASE_URL` is never put on a command line (it would show in `ps`, the
process list, shell history and cron logs), nor in an environment variable such as
`PGPASSWORD` of `docker exec`, `pg_dump` or `pg_restore`. Both scripts write it to a
temporary `.pgpass` file and give the PostgreSQL tools only the path, through `PGPASSFILE`:

- The file is created with `umask 077` (mode `0600`, owner only) and removed when the script
  ends, including on failure or interruption.
- Host mode: the file is a local temporary file (`mktemp`).
- Container mode (`KANBAI_PG_CONTAINER`): the content is sent on stdin to a file created
  with mode `0600` inside the container, so only its path appears in the `docker exec`
  arguments; the file is deleted from the container afterwards.
- `:` and `\` in the password are escaped as the `.pgpass` format requires.

Do not set `PGPASSWORD` in the cron line or in the scripts' environment. Keep
`DATABASE_URL` itself in a file readable only by the backup user (mode `0600`) or in the
secret store, and load it from there instead of writing it in the crontab.

### What is backed up

Each run creates `<backup_root>/<UTC timestamp>/` containing:

- `database.dump`: `pg_dump --format=custom` of the whole database (all history:
  archived teams and projects, archived tasks, sprints, blocking and approval history,
  attachment rows).
- `files/`: copy of `KANBAI_STORAGE_DIR` (attachments and avatars).
- `MANIFEST.sha256`: SHA-256 of the dump and of every stored file.

### Consistency

- The database is dumped first, in a single transaction snapshot, then the files are
  copied. An attachment uploaded after the dump is an orphan file (harmless). An
  attachment deleted between the dump and the copy would leave a row without its
  file. `backup.sh` detects this: after the copy, it reads `attachment.storage_key` and
  `developer.avatar` from the dump and checks that each referenced file exists under
  `files/`. For every missing file it prints the path on stderr, exits with status 1 and
  removes the partial backup directory, so no inconsistent backup is ever kept. Simply
  re-run the backup; it is still best scheduled outside working hours, when no one uploads
  or deletes attachments. `restore.sh` will refuse a backup whose manifest does not match,
  or that contains a file (including `database.dump`) the manifest does not list; every check
  (manifest, empty storage, empty database) runs before anything is written.
- Schedule: daily, e.g. with cron as the user running PHP:

```bash
0 2 * * * cd /var/www/kanbai && DATABASE_URL=... KANBAI_STORAGE_DIR=/var/lib/kanbai/files sh bin/backup.sh /var/backups/kanbai >> /var/log/kanbai-backup.log 2>&1
```

- Store the backup root on a different disk or host than the database and the storage
  directory. Keep a copy of `MCP_TOKEN_ENCRYPTION_KEY` and `APP_SECRET` in the secret store:
  without the encryption key, the stored MCP tokens cannot be read after a restore
  (see the variables table above).

### Retention

- `KANBAI_BACKUP_RETENTION_DAYS` (default `30`): backup directories older than this are
  deleted by `bin/backup.sh`. Only directories named with the backup timestamp are touched.
- Retention applies to **copies**, not to application data. Historical data (archived
  teams, projects and tasks, sprint and blocking history) is never purged by the backup
  process; it is kept in the database according to the archiving rules of the spec
  (TASK 034 is the only physical deletion, and it is an explicit user action).
- Consequence for restores: restoring a backup taken before a physical task deletion
  brings the deleted task back; re-delete it after the restore if needed.

### Restore procedure

1. Stop the web server and the Messenger worker (`messenger:stop-workers`), so no request writes during the restore.
2. Choose a backup directory `<backup>` (the most recent one that passed its manifest check).
3. Recreate an empty database, and empty the storage directory if it exists (`restore.sh` refuses a non-empty database or a non-empty storage directory unless `--force` is given; with `--force`, `pg_restore --clean` replaces the objects of the dump but keeps tables the dump does not contain, and files already in the storage directory are kept):

```bash
sudo -u postgres dropdb kanbai && sudo -u postgres createdb -O kanbai kanbai
mv /var/lib/kanbai/files /var/lib/kanbai/files.before-restore   # keep it until the restore is validated
```

4. Restore and verify:

```bash
DATABASE_URL=... KANBAI_STORAGE_DIR=/var/lib/kanbai/files sh bin/restore.sh <backup>
php bin/console doctrine:migrations:status --env=prod   # schema must match the release
```

5. Check a few records through the application (an archived task with its sprint history, an attachment download), then restart the web server and the worker.
6. Delete `files.before-restore` only once the restore is validated.

### Restore test

`sh bin/test-backup.sh` runs the full round trip on a dedicated database
(`kanbai_restore_test`, or `KANBAI_RESTORE_TEST_DB`) and a temporary storage directory:
migrations, seed data, backup, refusal of a tampered backup, of a file missing from the
manifest and of a non-empty target database (accepted with `--force`), simulated loss of
the database and files, restore, comparison of the database content and of every file,
retention check. It needs the docker compose `database` service (`KANBAI_PG_CONTAINER`,
default `kanbai-database-1`, used instead of host PostgreSQL tools when set), `php` on the
PATH and the database password in `KANBAI_DB_PASSWORD`. Run it after each change to the
scripts and before each release; a restore test that has not been run is not a backup.

On Windows, from Git Bash (`MSYS_NO_PATHCONV=1` keeps Git Bash from rewriting the `/tmp/...`
paths passed to `docker exec`; put the directory of `php.exe` on the PATH, a `php.bat`
wrapper is not enough):

```bash
KANBAI_DB_PASSWORD=... MSYS_NO_PATHCONV=1 sh bin/test-backup.sh
```

## Rotating the secrets (APP_SECRET, MCP_TOKEN_ENCRYPTION_KEY) and regenerating MCP tokens

The values once committed in `.env`, `.env.dev` and `.env.test` (TASK 078) are considered exposed. The `prod`
environment refuses to serve requests (`App\EventListener\ProductionSecretsListener`, `LogicException` naming the
variable) when `APP_SECRET` or `MCP_TOKEN_ENCRYPTION_KEY` is empty, a placeholder, one of the exposed values, or (for the
MCP key) not 64 hex characters.

1. Generate new values, outside the repository:
   `php -r "echo bin2hex(random_bytes(16));"` (`APP_SECRET`) and `php -r "echo bin2hex(random_bytes(32));"` (`MCP_TOKEN_ENCRYPTION_KEY`).
   Store them in real environment variables or the secrets vault, never in a tracked file.
2. `APP_SECRET`: replace it and restart. Signed URLs, remember-me cookies and CSRF tokens issued before are invalidated.
3. `MCP_TOKEN_ENCRYPTION_KEY`: the stored tokens are encrypted with the old key and become unreadable with the new one.
   Regenerating the tokens is mandatory: re-encrypting them would keep tokens protected by an exposed key.
   Deploy the new key, then run `php bin/console app:mcp-tokens:regenerate` (it calls
   `McpTokenManager::assignNewToken()` for every developer and flushes). Old tokens stop working at once; each
   developer reads the new token on their profile and must update their agents' configuration.
4. Back up the new key with the database, and destroy the old one once every token has been regenerated.
