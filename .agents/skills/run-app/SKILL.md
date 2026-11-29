---
name: run-app
description: Start KanbAI locally and give the user a link to the running app. By default, build this checkout and run `kanbai serve` on the real forges (GitHub, GitLab) with the user's own configuration. On request, run it on the in-memory fake forge instead (demo data, screenshots, `pnpm dev` with hot reload). Use when the user asks for a link to the app, to run, start or open KanbAI, or to try a change in the real app.
---

# Run KanbAI

Default to the real build on the real forges. Use the fake forge only when the user asks for it
(fake forge, fake data, demo, seed, `pnpm dev`, hot reload), or when the task is a PR screenshot
or a journey that must not write to a real repository.

Always start your own server on a free port. Other sessions often hold port 4242, sometimes with
the fake forge. Never hand the user, or write to, a server another session started.

Each command has a bash version (Git Bash on Windows, any shell elsewhere) and a PowerShell
version. Use the one for the shell you run. `pnpm` commands are the same in both.

## Real build (default)

1. Build this checkout:

   ```bash
   pnpm install --frozen-lockfile
   pnpm build
   ```

2. Check the forge logins. `gh` serves github.com, `glab` serves GitLab hosts, and
   `KANBAI_TOKEN_<HOST>` overrides both. A missing tool or login is not a blocker: report it.

   ```bash
   gh auth status
   glab auth status
   ```

3. Start the server as a background command, so it outlives your turn. `--port 0` picks a free
   port. Once it listens, `--json` prints `{ "url", "port", "forge": "real" }` as indented
   JSON over several lines. Make
   sure `KANBAI_FORGE` is unset or `real`, and leave `KANBAI_CONFIG` unset, so the server reads
   the user's own configuration (`%APPDATA%\kanbai\config.json` on Windows,
   `~/.config/kanbai/config.json` elsewhere).

   ```bash
   env -u KANBAI_FORGE -u KANBAI_CONFIG node packages/cli/dist/bin.js serve --no-open --port 0 --json
   ```

   ```powershell
   Remove-Item Env:KANBAI_FORGE, Env:KANBAI_CONFIG -ErrorAction SilentlyContinue
   node packages/cli/dist/bin.js serve --no-open --port 0 --json
   ```

   Read the URL from the command's output. Exit code 2 with `web-app-missing` means the build
   did not run.

4. Check it before you reply:

   ```bash
   curl -s -o /dev/null -w "%{http_code}\n" <url>/   # 200
   curl -s <url>/api/me                            # one entry per followed host
   ```

   ```powershell
   curl.exe -s -o NUL -w "%{http_code}\n" <url>/
   curl.exe -s <url>/api/me
   ```

   `/api/me` lists the logged-in user of each host the configuration follows. `{"hosts":[]}`
   means no repository is followed yet: tell the user to add one on the Repositories screen. Do
   not edit their configuration file yourself. A host with `"ok":false` carries the login
   command to run. A user named `alice` means you reached a fake forge, not your server.

5. Reply with:
   - the URL;
   - the branch and commit you built;
   - the account logged in on each host, and the logins that are missing;
   - the followed repositories, or that there are none yet;
   - that the server keeps running in the background until the user asks you to stop it.

   Writes go to the real repositories. Say so if the user plans to test writes.

## Fake forge (on request)

The fake forge keeps its data in memory. Writes last as long as the server and nothing reaches
the network. Its current user is `alice`, and the basic seed
(`packages/core/test/fixtures/basic-seed.json`) holds `acme/api` and `acme/web` on github.com.

### Built app

The same build as the real one, with a seed and a throwaway configuration file in your
scratchpad, so the user's configuration is left alone:

```bash
pnpm install --frozen-lockfile
pnpm build
cat > "<scratchpad>/kanbai-config.json" <<'JSON'
{ "version": 1, "repos": [
  { "forge": "github", "host": "github.com", "path": "acme/api" },
  { "forge": "github", "host": "github.com", "path": "acme/web" }
] }
JSON
KANBAI_FORGE=fake \
KANBAI_FAKE_SEED=packages/core/test/fixtures/basic-seed.json \
KANBAI_CONFIG="<scratchpad>/kanbai-config.json" \
node packages/cli/dist/bin.js serve --no-open --port 0 --json
```

```powershell
pnpm install --frozen-lockfile
pnpm build
Set-Content -Path "<scratchpad>\kanbai-config.json" -Value @'
{ "version": 1, "repos": [
  { "forge": "github", "host": "github.com", "path": "acme/api" },
  { "forge": "github", "host": "github.com", "path": "acme/web" }
] }
'@
$env:KANBAI_FORGE = 'fake'
$env:KANBAI_FAKE_SEED = 'packages/core/test/fixtures/basic-seed.json'
$env:KANBAI_CONFIG = "<scratchpad>\kanbai-config.json"
node packages/cli/dist/bin.js serve --no-open --port 0 --json
```

Run `serve` in the background, in the same command as the variables it needs. `--json` must print `"forge":"fake"`, and
`<url>/api/me` must answer with `alice`. Another seed must follow the `FakeForgeSeed` shape of
`@kanbai/core`, and the configuration must follow its repositories.

### Dev servers (hot reload)

Use `pnpm dev` when the user wants to edit the sources and see the result without a build. It
runs the API from the sources on the fake forge with the basic seed, follows the seed's
repositories in memory, and starts Vite, which proxies `/api` to the API.

The API listens on `KANBAI_DEV_API_PORT` (4242 when unset), and Vite reads the same variable.
Pick a free port first:

```bash
port=$(node -e "const s=require('node:net').createServer().listen(0,'127.0.0.1',()=>{console.log(s.address().port);s.close()})")
KANBAI_DEV_API_PORT=$port pnpm dev
```

```powershell
$env:KANBAI_DEV_API_PORT = node -e "const s=require('node:net').createServer().listen(0,'127.0.0.1',()=>{console.log(s.address().port);s.close()})"
pnpm dev
```

Run both lines as one background command. Run separately, the variable is lost and the API falls
back to 4242. If another session holds 4242, Vite then proxies to that session's server.

Before you reply, check that the output has `KanbAI dev API on http://127.0.0.1:<port>` with the
port you picked. Without that line, or with another port, stop the command and start again.
Vite takes 5173, or the next free port. Give the user the URL Vite prints
(`Local: http://localhost:<port>/`), not the API port.

## Stopping

Stop the background command when the user asks, or when you started the server only for your
own check or screenshots. Stop only the servers you started.
