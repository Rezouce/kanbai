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

## Emails and the Messenger worker

Emails (invitations, password reset) are sent through Messenger: the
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

Without a worker, invitation and password reset emails stay queued. In dev, run the same `messenger:consume
async` command if `MAILER_DSN` points to a real/catch-all SMTP (e.g. Mailpit). In the test
environment the `async` transport is `sync://` (`config/packages/messenger.yaml`): emails
are sent in-process and checked with the mailer assertions.

The SPA shell `public/build/index.html` is returned by Symfony for every non-`/api`
GET route (client-side routing); hashed assets in `public/build/assets/` should be
served by the web server with long-lived cache headers.

## File storage, backups and limits (to be completed)

- Attachments and images are stored in `KANBAI_STORAGE_DIR`, outside the web root,
  and served through the API (access checks). Directory must be writable by PHP.
  Files are named by an opaque random key (`<dir>/<2 first chars>/<key>`); the
  original name, MIME type and size are in the `attachment` table. The database
  and this directory form a single data set: back them up and restore them together.
- No application size limit: any format and any size are accepted by the storage layer.
- Upload limits: align `upload_max_filesize` / `post_max_size` (PHP) and
  `client_max_body_size` (Nginx) with the limit chosen in TASK 029.
- Backups (TASK 076): daily `pg_dump` of the database + copy of `KANBAI_STORAGE_DIR`,
  with a retention policy and a periodic restore test.
- Logs: `var/log/` (Monolog); rotate them, and never log MCP tokens or passwords.
