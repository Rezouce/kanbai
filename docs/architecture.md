# KanbAI v2 architecture

What KanbAI v2 is, its stack, packages, local configuration, forge access, CLI contract, local server and testing rules. The rules for the data KanbAI reads and writes on the forges are in [forge-conventions.md](forge-conventions.md).

Source: reference issue [#3](https://github.com/Rezouce/kanbai/issues/3). When a task issue and this document disagree, the task wins for its own scope; report the conflict in the pull request description.

## What KanbAI v2 is

KanbAI v2 is a rewrite, from scratch, of the Symfony application kept on the branch [`legacy/symfony`](https://github.com/Rezouce/kanbai/tree/legacy/symfony). It no longer stores tasks. Tasks are **issues on GitHub or GitLab** (the "forge"). KanbAI is a local tool, run by one user on their own machine, that:

- follows a list of repositories (1 KanbAI project = 1 repository);
- reads and writes issues, labels, milestones, reactions and comments through the forge APIs;
- computes what the forge cannot (Ready for work, sprint history, capacity, meeting report);
- offers a web UI on `localhost` and a CLI (`kanbai`) used by humans and AI agents.

Guiding principle: **KanbAI adapts to what the forges allow, never the reverse. The forge is the authority.** KanbAI reads state from the forge and never refuses to display something because it was changed outside KanbAI. It may warn.

Only features available on **both GitHub and GitLab Free** are used. Not used: GitHub Projects, GitHub issue types, GitHub sub-issues/dependencies, GitLab scoped labels, GitLab iterations, GitLab weight, GitLab multiple assignees, GitLab blocking links.

No users, no accounts, no MCP server, no anonymization.

Files in a task description are stored on the forge. One exception to the rule above, decided in
[#94](https://github.com/Rezouce/kanbai/issues/94): KanbAI uploads files on GitLab only, to the
project's uploads (`POST /projects/:id/uploads`, where the GitLab UI puts a file dragged into an
issue), and writes their Markdown in the description. GitHub has no public API to upload issue
attachments: there, the description editor links to the issue on GitHub, where users drag files
in. KanbAI renders whatever Markdown the issue contains.

All UI text, generated forge content, code and docs are in **English**.

## Stack

- TypeScript (strict), Node 24 LTS minimum, ESM only.
- pnpm workspaces monorepo. `corepack enable` provides pnpm.
- Front: Vue 3 + Vite + Vue Router + Tailwind CSS v4.
- Back: Hono on Node (`@hono/node-server`), typed client for the front with Hono RPC (`hc`).
- CLI: `commander`.
- Validation: `zod`. YAML: `yaml`. Markdown preview: `markdown-it` + `dompurify`.
- Tests: Vitest everywhere, Playwright for end-to-end. **No test touches the network**: tests use the in-memory fake forge.
- Lint/format: ESLint (typescript-eslint, eslint-plugin-vue) + Prettier.
- Pin exact dependency versions in `package.json`.

## Packages

| Path              | Name             | Content                                                                                                                                                                    |
| ----------------- | ---------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `packages/core`   | `@kanbai/core`   | Domain types, label conventions, `.kanbai.yaml`, issue template, comment formats, rules, services, `ForgeClient` interface, fake forge. No HTTP server, no Vue.            |
| `packages/forges` | `@kanbai/forges` | GitHub and GitLab implementations of `ForgeClient`, token discovery through `gh` / `glab`, `createServices` (composition root of the CLI and the server), `describeError`. |
| `packages/server` | `@kanbai/server` | Hono app exposing the services as a JSON API, serving the built web app. Exports its `AppType` for `hc`.                                                                   |
| `packages/web`    | `@kanbai/web`    | Vue app.                                                                                                                                                                   |
| `packages/cli`    | `kanbai`         | The only published package. Bin `kanbai`: task, repo and sprint commands, which need no server, and `kanbai serve` (starts the server with the bundled web app).           |

Dependency direction: `core` ← `forges` ← `server` ← `cli`; `web` depends only on `server` types (for `hc`) and on its own code.

## Reusing the legacy app

Read legacy files with `git show legacy/symfony:<path>` (after `git fetch origin legacy/symfony`). Worth reusing:

- `frontend/src/styles/theme.css`: design tokens (colors, radii, shadows, fonts, dark mode). Port them into the Tailwind theme.
- `frontend/src/components/ui/AppIcon.vue`: stroke icon set.
- `frontend/src/views/*.vue`, `frontend/src/components/**`: layouts of the backlog, Kanban, task detail, sprint preparation, sprint closing, closed sprints and meeting report screens. Reuse layout and visual design, not logic (teams, approvals rules, rich text are gone).
- `Kanbai.md`: the v1 specification, for the intent behind sprint rules (TASK 045 to 058).

## User configuration

File: `$XDG_CONFIG_HOME/kanbai/config.json`, else `~/.config/kanbai/config.json`; on Windows `%APPDATA%\kanbai\config.json`. Overridable with env `KANBAI_CONFIG`.

```json
{
  "version": 1,
  "team": "api",
  "repos": [
    { "forge": "github", "host": "github.com", "path": "acme/api" },
    { "forge": "gitlab", "host": "gitlab.example.com", "path": "group/sub/web" }
  ]
}
```

A repository entry may carry `"name": "Billing"`, its display name, set on the Repositories screen
and shown instead of `host/path` in the filters and task rows. `readUserConfig` gives the names
apart, in `UserConfig.names` (by `repoNameKey`, lowercased `host/path`), so that repository
references never carry it; `writeUserConfig` puts them back on their entries.

`team` is optional: the team of the user, a team key of the `teams` of `.kanbai.yaml`. In a
repository shared by several teams, the screens and the CLI show the tasks and the sprints of
that team (see Teams in [forge-conventions.md](forge-conventions.md#teams)). Set on the
Repositories screen or with `kanbai team`.

No other local state. No database. Tokens are never stored by KanbAI.

A missing file is an empty list. Writes go to a temporary file next to it, then rename it over the file, creating the directory when needed. Implemented in `packages/core/src/config/user-config.ts`.

`RepositoryService` (`packages/core/src/services/repositories.ts`) follows and unfollows repositories. Following refuses, as a typed result `{ ok: false, code, message, details }`: `forge-required` (host other than `github.com` / `gitlab.com` without forge kind), `forge-mismatch`, `repo-not-found`, `missing-rules` (details carry the default `.kanbai.yaml`), `invalid-rules` (details carry the errors). Other forge errors are thrown. `list()` reads every repo's rules again and reports `ok`, `missing-rules`, `invalid-rules` or `unreachable`, with its display `name`; `rename(repo, name)` saves or removes the display name; `getUserTeam()` / `setUserTeam(team)`
read and save the team of the user (`invalid-team` for a key that is not kebab-case); `getRules()` caches valid rules in memory until `refresh()`. A rules read fetches the repository and its `.kanbai.yaml` at the same time, and concurrent reads of a repository (`getRules`, `list`, `follow`) share one, never across a `refresh()`.

`TaskReadService` (`packages/core/src/services/tasks-read.ts`) serves the reads of the UI and the CLI. `listBacklog(filters)` returns the open issues of every followed repository with valid rules, in backlog order, with status, type, priority, estimate, assignee, milestone, Ready, approvals counts and anomalies; filters are multi-valued and combine (repo, type, priority, status, assignee with `null` for unassigned, ready, blocked, milestone with `null` for none, sprint number, anomalies only). Repositories that cannot be read (`missing-rules`, `invalid-rules`, `repo-not-found`, `unreachable`) and failed label provisioning are reported in `warnings`, never thrown. `listAvailableForAgents()` returns the To do, unassigned, not blocked tasks of the active sprint (injected `activeSprint`, by default the highest N with an open `Sprint <N>` milestone). `listSprintTasks(n, filters)` returns the issues of the `Sprint <N>` milestones, open and closed, with the backlog filters and in backlog order, each with `planned` (a start comment of sprint N and no added comment): the Kanban. `getTask(ref)` adds the description, the Definition of Done, comments (KanbAI-generated ones flagged and parsed), valid and stale approvers, block cycles (from `blocked` label events, reason from the nearest `KanbAI · Blocked` comment of the cycle), sprint history (start, added and closing records per sprint, Not planned when there is no start comment) and closing pull/merge requests; refusals are `not-followed`, `task-not-found` and the rules refusals. Every task returned went through `syncReadiness`, at most 4 at a time, one sync per issue at a time; `readReadiness` then `writeReadiness`; `readReadiness` reads the 👍 and the last content change at the same time, and neither when the issue was listed with no 👍 (`IssueSnapshot.approvalReactionCount` 0: GitHub's `reactions["+1"]`, GitLab's `upvotes`); when the writes fail, the computed Ready is kept and the task comes with a `readiness-sync-failed` warning, while a failed read reports the repository `unreachable`. Reads are cached in memory per repository until `invalidate(repo)`; `noteAttached(repo, sprint, numbers)` (called by the sprint start and by adding to the active sprint) makes the sprint reads fetch those issues one by one while the forge does not list them in the milestone yet (GitHub lists them a few seconds late), for 5 minutes at most; `refreshAll()` also clears the rules cache.

## Forge access

- Hosts: `github.com`, `gitlab.com`, and self-hosted hosts (GitHub Enterprise Server, self-managed GitLab). For a host other than the two public ones, the forge kind must be given explicitly when following a repo.
- API base: GitHub `https://api.github.com` for github.com, `https://<host>/api/v3` (REST) and `https://<host>/api/graphql` otherwise. GitLab `https://<host>/api/v4`.
- Token: obtained at runtime from the official CLIs, run with `execFile` (no shell, 10 s timeout), and cached in memory per process. Never stored, never logged, never part of an error message. GitHub: `gh auth token --hostname <host>`. GitLab: `glab config get token --host <host>`, which reads the config file, the OS keyring and `GITLAB_TOKEN` in current `glab` versions; when it prints nothing (older versions do not read the keyring), the token line of `glab auth status --hostname <host> --show-token` is parsed. Missing CLI or not logged in → error telling the exact command to run (install URL, or `gh auth login --hostname <host>` / `glab auth login --hostname <host>`).
- Token override for CI and power users: env `KANBAI_TOKEN_<HOST>`, with the host upper-cased and every non-alphanumeric character replaced by `_` (`KANBAI_TOKEN_GITHUB_COM`, `KANBAI_TOKEN_GITLAB_EXAMPLE_COM`). It wins over the CLIs.
- Repository URLs accepted when following a repo: `https://github.com/acme/api`, `git@github.com:acme/api.git`, `ssh://git@host:2222/group/web.git`, `gitlab.example.com/group/sub/web`. Implemented in `packages/forges/src/auth/`.
- The current user is read from the forge (`GET /user` on both).
- GitHub adapter (`packages/forges/src/github/`, `createGitHubForge`): plain `fetch`, REST for issues, labels, comments, reactions, milestones and files; GraphQL for the issue timeline (content changes, label events) and `closedByPullRequestsReferences`. `supportsUploads` is false and `uploadFile` throws a `ForgeError`: GitHub has no API for issue attachments. Milestone titles are resolved to numbers once per repository. GitHub milestones have no start date; a due date is written at 12:00 UTC because GitHub stores it as a US Pacific date.
- GitLab adapter (`packages/forges/src/gitlab/`, `createGitLabClient`): `fetch` against `/api/v4`, token sent as `Authorization: Bearer` (works for personal and OAuth tokens from `glab`). Project id = URL-encoded path (`group%2Fsub%2Fweb`), issue number = `iid`. Comment ids are `<iid>:<note id>`, since GitLab needs the issue to update a note. Content changes come from system notes (`changed title`, `changed the description`, and `marked the checklist item` when a checkbox is ticked, matched in `system-notes.ts` only) and `sp:*` label events. `closeAsNotPlanned` is ignored: the `abandoned` label carries the meaning. `uploadFile` posts the file as `multipart/form-data` to `/projects/:id/uploads` and keeps the Markdown GitLab returns (`/uploads/<secret>/<name>`, relative to the project).
- Both adapters' tests replay recorded HTTP exchanges (`packages/forges/test/fixture-fetch.ts`, fixtures in `packages/forges/test/fixtures/<forge>/`) and run the shared contract suite `@kanbai/core/test/forge-contract`.

## CLI contract (for agents)

`kanbai <command> [--json]`. Task reference: `<repo-path>#<number>` (e.g. `acme/api#12`, `group/sub/web#7`); prefix with `<host>/` only when two followed repos share the path. Exit codes: `0` success, `1` business refusal, `2` usage error, `3` forge or authentication error. With `--json`, stdout is one JSON document; errors go to stderr as `{"error":{"code":"...","message":"..."}}`.

Commands, JSON shapes and error codes: [cli.md](cli.md). Everything the web UI does is a command (tasks, repositories, sprint reads and additions), except starting and closing a sprint, which stay in the web UI on purpose. The CLI calls the services of `@kanbai/core` directly, built by `createServices` of `@kanbai/forges`, with no server running; it loads `@kanbai/server` only for `kanbai serve`. Failures go through `describeError` of `@kanbai/forges`, which the server also uses: a category (`refusal`, `forge`, `config`) the CLI maps to its exit code and the server to an HTTP status. Its entry `runCli(argv, runtime)` returns the exit code; tests run it in-process against the fake forge.

## Local server

`kanbai serve [--port 4242] [--no-open]` binds `127.0.0.1` only. It rejects requests whose `Host` is not `127.0.0.1:<port>` or `localhost:<port>`, and non-GET requests whose `Origin` is not that origin (protection against DNS rebinding and CSRF, since the server acts with the user's forge tokens). Forge reads are cached in memory per repo; any write to a repo and `POST /api/refresh` clear the cache. The UI reads on screen open and has a Refresh button. No polling.

Implemented in `packages/server/src/`:

- `createServices({ forge: 'real' | 'fake', seedFile? })` of `@kanbai/forges` is the composition root, shared with the CLI; it builds the services with `createKanbaiServices` of `@kanbai/core`. Real: clients from `createForgeProvider()` of `@kanbai/forges`, one per forge kind and host, tokens from `KANBAI_TOKEN_<HOST>` or `gh` / `glab`. Fake: one fake forge loaded from `seedFile`, else env `KANBAI_FAKE_SEED`, serving the seed's host; any other host gets an empty fake forge, so nothing reaches the network. Both modes read the configuration file (`KANBAI_CONFIG` points a fake run at its own file). `refresh()` clears the rules cache and the token cache, and in real mode builds new forge clients (their milestone and user caches go with them); fake forges are kept, since they are the forge.
- `createApp({ services, staticDir?, port? })` returns the Hono app; `AppType` is its type. `startServer({ services, port, host: '127.0.0.1' })` listens and gives the actual port (port 0 picks one).
- Requests to a `Host` other than `127.0.0.1:<port>` / `localhost:<port>` get 403 `forbidden-host`. Requests other than GET and HEAD without that `Origin` (missing included) get 403 `forbidden-origin`.
- Errors are answered `{ "error": { "code", "message", "details" } }`. Routes throw a service refusal with `refuse(refusal)` (or `unwrap(result)` in `routes/shared.ts`): 404 for `task-not-found` and `sprint-not-found`; 422 for the refusals of the request as written (`forge-required`, `forge-mismatch`, `repo-not-found`, `missing-rules`, `invalid-rules`, `invalid-repo-url`, `invalid-title`, `unknown-type`, `unknown-team`, `invalid-team`, `dod-required`, `invalid-story-points`, `invalid-priority`, `invalid-assignee`, `reason-required`, `empty-comment`, `empty-selection`, `invalid-selection`, `task-unavailable`, `missing-story-points`, `invalid-entries`, `ambiguous-repo`, `uploads-unsupported`, `invalid-file`, `file-too-large`); 409 for any other code. An upload body over the size limit gets 413 `file-too-large` before it is read. Params, query and bodies are validated with zod through `validate()` (`validation.ts`, a `@hono/zod-validator` wrapper): a mismatch → 400 `invalid-request` with `details.issues`. `LabelCaseConflictError` → 409 `label-case-conflict`. Forge `ForgeAuthError` → 401 `forge-auth`, `details.login` carrying `gh auth login --hostname <host>` / `glab auth login --hostname <host>`; a token that `gh` / `glab` cannot give → 401 `forge-auth` with the token provider's message, `details` carrying `forge`, `host`, `reason`, and `login` only when the reason is `not-logged-in`. `ForgeRateLimitError` → 429 `forge-rate-limit` with `Retry-After`. `ForgeNotFoundError` → 404 `forge-not-found`. `SprintStartIncompleteError` / `SprintCloseIncompleteError` → 502 `sprint-start-incomplete` / `sprint-close-incomplete`, `details.progress` telling what was written per repo. Other `ForgeError` → 502 `forge-error`. `UserConfigError` → 500 `invalid-config`. Anything else → 500 `internal-error` with a generic message; the detail goes to stderr, with anything shaped like a token redacted.
- Routes: `GET /api/health`, `GET /api/me` (current user of every followed host, each `{ ok: true, user }` or `{ ok: false, error }`, so one host failing does not hide the others), `POST /api/refresh`, the repository routes (`routes/repos.ts`), `GET /api/backlog` (`routes/backlog.ts`), the task routes (`routes/tasks.ts`), and the sprint routes and `GET /api/capacity` (`routes/sprints.ts`), and `GET` / `PUT /api/team` (`routes/team.ts`). Every route, with request and response examples, is in [api.md](api.md). Unknown `/api/*` paths get a JSON 404.
- Task URLs: `/api/tasks/<host>/<repository path>/<number>[/<action>]`, the path with its slashes unencoded (`:path{.+}`), so nested GitLab groups survive; the forge kind comes from the followed repository in the configuration. `Services` carries `taskReads`, `taskWrites`, `taskWorkflow` and `sprints`; `refresh()` runs `taskReads.refreshAll()`.
- The app uses Hono's `PatternRouter`. The default router cannot hold `:path{.+}` followed by more segments next to `/sprints/active/…` and `/sprints/:number/…`: its regular expression refuses the set, and its trie fallback then misses the task routes. Every route test runs against the whole app, so a router change that breaks one shows.
- `staticDir` is served for every other path, with `index.html` for paths that are not files (client-side routes).
- The web app imports `AppType` with `import type` only (`packages/web/src/api.ts`, `hc<AppType>`). ESLint refuses value imports from `@kanbai/server`, any import of `@kanbai/core`, `@kanbai/forges` or `node:*`, and Node globals in `packages/web/src`. The web tsconfig loads Node types only because the server sources it type-checks use them.

## Packaging

`kanbai` (`packages/cli`) is the only published package. It is not published yet.

- `pnpm build` builds the web app with Vite (`packages/web/dist`), then bundles the CLI and the
  server with tsdown (`packages/cli/tsdown.config.ts`) into `packages/cli/dist` (`bin.js`,
  `index.js` and its `index.d.ts`), and copies the web app into `packages/cli/dist/web`.
  `kanbai serve` serves that directory (`defaultWebDir()` in `packages/cli/src/serve.ts`). It
  also copies `docs/agent-guide.md` to `packages/cli/dist/agent-guide.md`, which
  `kanbai help agents` prints (`packages/cli/src/agent-guide.ts`; from the sources it reads
  `docs/`).
- Licenses: `LICENSE` (MIT) sits at the root and, as a copy, in `packages/cli`, since npm ships
  only the one in the package directory. Vite writes the licenses of the libraries inlined in
  the web app to `packages/web/dist/THIRD-PARTY-LICENSES.md` (`build.license`), which lands in
  `packages/cli/dist/web` with the rest of the app.
- The workspace packages (`@kanbai/core`, `@kanbai/forges`, `@kanbai/server`, and `@kanbai/web`
  for the build order) are devDependencies of `kanbai`, inlined in the bundle. Its
  `dependencies` are the npm packages they use, at the same versions; `src/package.test.ts`
  checks it, and the build fails when the bundle would import or inline anything else
  (`deps.onlyImport`, `deps.onlyBundle`). `publishConfig.exports` drops the `@kanbai/source`
  condition from the published manifest.
- `pnpm smoke` (`scripts/smoke.js`, after `pnpm build`, also run by CI): `pnpm pack`, installs
  the tarball with `npm install --global` into a temporary prefix, checks that it ships
  `LICENSE` and `dist/web/THIRD-PARTY-LICENSES.md`, runs `kanbai --version` and `kanbai help agents`, then
  `kanbai serve --no-open` on a free port with `KANBAI_FORGE=fake`, fetches `/`, a script of the
  web app and `/api/health`, and stops it. It needs the npm registry, for the dependencies.

## Web app

Implemented in `packages/web/src/`:

- Theme: Tailwind CSS v4 (`@tailwindcss/vite`), tokens in the `@theme` block of `styles/main.css`, ported from the v1 `theme.css` with the same light and dark (`prefers-color-scheme`) values: `--color-*` (page, surface, text, border, accent, success, danger, warning, tints, backdrop), `--radius-control` / `-card` / `-dialog`, `--shadow-popover`, `--font-sans`, `--font-mono`. The default Tailwind palette is removed, so components can only use tokens (`bg-surface`, `text-text-secondary`, `bg-tint-violet-bg`); `test/theme.test.ts` refuses hardcoded colors in `.vue` files.
- Shell (`App.vue`): side navigation (Backlog, Kanban, Sprints, Repositories), header with the current user of each followed host (`GET /api/me`, one failing host shows its error with the login command) and the Refresh button. Refresh calls `POST /api/refresh`, then mounts the current screen again, so a screen reads its data when it mounts and needs nothing else to support Refresh.
- Routes (`router.ts`): `/backlog` (default), `/kanban`, `/sprints`, `/sprints/start`, `/sprints/close`, `/sprints/:number`, `/sprints/:number/report` (`:number` a positive integer without leading zero: anything else is Page not found), `/tasks/:ref(.*)` (the `#` of the reference percent-encoded: `/tasks/acme/api%2312`), `/repositories`. `meta.title` names the screen, `meta.section` the highlighted navigation item.
- API: `useApi()` (`composables/useApi.ts`) gives the `hc<AppType>` client provided by `provideApi`, `loading`, `error`, `call(request)` (body, or `undefined` with `error` set) and `send(request)` (throws). Failures become `ApiError` (`api.ts`): `status`, `code`, `message`, `details`, and `loginCommand` for forge authentication errors; `status` 0 with `network-error` when the server cannot be reached.
- UI primitives (`components/ui/`): `AppIcon` (v1 icon set without teams, developers and invitations; paths in `icons.ts`), `AppButton`, `AppPill` (tones and tints), `AppDialog` (modal, focus trap, Escape and backdrop close, focus restored), `ConfirmDialog` (v1 `ConfirmedAction`), `ErrorBanner` (login hint on 401), `EmptyState`, `UserAvatar`.
- Backlog (`views/BacklogView.vue`, `components/backlog/`): rows of `GET /api/backlog` (priority, repository, number, title, type, estimate, approvals `valid/required`, assignee). The whole card opens the task screen. A band on its left tells the state, the most urgent first: red Blocked, yellow Needs attention (an anomaly, or To do but not Ready: missing approvals…), blue In progress, green Ready (`rowState()` in `backlog.ts`); its tooltip and a screen reader text name every state that applies, with the anomalies and the reasons it is not Ready. The 👍 button of a row approves the task, or withdraws the approval when the current user (`GET /api/me`) is in `approvals.validBy`. The repository shows its display name when it has one. An icon button next to the count clears the server cache (`POST /api/refresh`) and reads the backlog again, for tasks created on the forge. The filters are kept in the URL query with the names and values of `GET /api/backlog` (`?priority=high&assignee=`), and sent as is; a value a closed filter does not know is dropped. Repositories that cannot be read are listed in a banner linking to `/repositories`. "New task" (`NewTaskDialog.vue`) offers the repositories with valid rules and their types (the first one chosen until changed), marks story points "(optional)" only when the type allows it, and gives a field refused by `POST /api/tasks` a red border, its reason in the tooltip and for screen readers. Once created, the task is shown at its place even when the forge does not list it yet (`withTask()`), with a notice that goes after two seconds. The priority and the type are pill-shaped selects and the story points a small field, edited in place with `useOptimisticField()` (`composables/useOptimisticField.ts`): the new value shows at once, `SaveStatus` shows a spinner while the forge is written, then a check for two seconds, or a cross with the old value back and the refusal in the banner; a write reads the backlog again. Adding to the active sprint is on the task screen. Without an active sprint, the toolbar links to `/sprints/start`. The filter drop-downs are built by `backlogFilterGroups()` (`backlog.ts`), shared with the sprint start.
- Sprint closing (`views/SprintCloseView.vue`, `components/sprints/closing.ts`): `/sprints/close` lists the tasks of `GET /api/sprints/active/closing` (title, repository, assignee, current status, Planned / Not planned, estimate at start, planned SP) with the Done SP and Remaining SP inputs; Remaining is 0 and read-only for a Done task. The status of a task without closing comment is a pill-shaped select (`components/sprints/ClosingStatusSelect.vue`) written on the forge at once with the workflow routes: To do, Start with `keepAssignee` (closing a sprint takes no task over), Done, and Abandon after a dialog that asks for the reason; a refusal shows under the select, which goes back to the status read. "Close sprint" waits for the status writes on their way. A changed status updates the row, status and assignee (a Done task left open again gets an empty Remaining instead of its 0), and checks the entries again, since the closing writes the status read from the forge. Every change is checked with `POST /api/sprints/active/closing/validate` 300 ms after the last keystroke (an answer for older entries is dropped); the violations give their field a red border and are read by screen readers only; the revised total and the comment field are computed in the page (`localRevisedTotal()`, `needsComment()`), so they answer at once: the field shows while the revised total differs from the estimate at start, never for a task without estimate at start (the comment is sent only while it shows). The first empty field gets the focus, and Enter opens the closing confirmation once the entries are checked. A task whose closing comment an interrupted closing already posted shows its values read-only and sends no entry. Tasks with an unreadable sprint comment need `acceptCorruptedRecords`, a checkbox. A failed check offers "Check again". Refused checks that say the sprint changed on the forge (a task the table does not show, or `not-in-sprint`) are listed in a banner whose button reads the sprint again, keeping what was typed; so does a 409 `no-active-sprint` or `sprint-mismatch` from validate or close. When the sprint read again has another number, what was typed is dropped. "Close sprint" is enabled when the latest check of the entries shown has no violation, and asks for a confirmation naming the number of repositories whose milestone closes (the active sprint's repositories of `GET /api/sprints`). A closed sprint opens `/sprints`. A 502 `sprint-close-incomplete` lists `details.progress` per repository and reads the sprint again; a 422 `invalid-entries` stays in the confirmation and shows `details.checks`.
- Sprint start (`views/SprintStartView.vue`, `components/sprint/`): refused while a sprint is active (`GET /api/sprints`, or an `active-sprint-exists` error of the preview), with links to the Kanban and the closing. Otherwise the backlog with its filters (URL query, as on the backlog screen), each row with a checkbox disabled unless the task is Ready, and when its type requires story points and it has no estimate; the reasons are in the tooltip and in `aria-describedby`. The selected tasks keep their place when the filters hide them. Each one has a planned SP field prefilled with the estimate. Every selection change, and each planned SP edit after 300 ms, sends `POST /api/sprints/preview`; the newest answer wins. Its violations are shown under their task, with its total, sprint number, capacity (the last closed sprints, Not planned Done SP apart, the average) and warnings. Start is disabled while a preview is pending, with a violation or a blocking error, or a planned SP that is not a number. With warnings, a dialog lists them and the start sends their `confirmations`; a 409 `confirmation-required` opens it again with the warnings the server names plus the ones already confirmed, all sent again. A 502 `sprint-start-incomplete` offers to finish the start with `resume`, which later previews and starts carry until a start succeeds or the server answers `resume-mismatch` (the sprints are then read again). While a planned SP is not a number, the previous answer is dropped and the total is the local sum. A started sprint opens `/kanban`.
- Task detail (`views/TaskDetailView.vue`): `TaskActions` offers Start only for a To do task of the active sprint (attached to its milestone), "Add to active sprint" for an open task outside it, and shows the refusal; there is no Done action, a merged pull/merge request closes the issue. In a `ConfirmDialog` (Block, Abandon), Enter in a one-line field confirms. `TaskSidePanel` writes the type, the priority, the story points (on blur or Enter) and the assignee with `useOptimisticField()`, the status inside the field. The login field suggests the users of `GET /api/tasks/…/assignees` (a `datalist`, read on its first focus), next to Assign and Assign me. The approvals card adds or withdraws the current user's 👍 (`POST` / `DELETE …/approval`; the server gives again a 👍 that no longer counts), reads the task again with `POST …/refresh`, and names the `.kanbai.yaml` rule the required count comes from.
- Files in descriptions (`components/markdown/MarkdownEditor.vue`, given the task's `repo`): on GitLab, an Attach files button, a drop or a paste of files (not text copied from an office app with its picture: plain text next to HTML or RTF pastes as text) uploads each one with `POST /api/repos/…/uploads`; a placeholder (`[Uploading name…]()`) stands at the cursor until the Markdown of the stored file replaces it, or is removed with the error shown under the editor. Save and Create are disabled while files upload (`v-model:uploading`, back to false when the editor closes mid-upload). In the New task dialog, the repository cannot change while files upload (`uploaded` gives the project a file went to), the preview resolves `/uploads/…` in the chosen GitLab project, and a warning names the project of files still in the description when another repository is chosen, since GitLab uploads belong to one project. On GitHub, the editor says files are added on GitHub and links to the issue (no link yet in the New task dialog); a file dragged over or pasted only highlights that hint (the drop is refused, so the browser does not open the file).
- Kanban (`views/KanbanView.vue`, `components/kanban/`): the tasks of `GET /api/sprints/active` in three columns, filtered by repository, type and assignee (the columns are the statuses). Every card has the same height, the band of the backlog for an open task, and a Block / Unblock button (Block asks a one-line reason). An open card dropped on another column moves there at once with a spinner while the forge is written: In progress starts it (a task assigned to someone else asks whether to take it over or keep the assignee), To do moves it back, Done closes it; a refusal puts it back and shows why; the board is read again after each write. No notice: the card shows where it went.
- Repository names (`composables/useRepoNames.ts`): the display names of `GET /api/repos/names`, read once per API client and shared by every screen (task header, sprint list, reports, sprint start, closing, Kanban); `setName` updates them after a rename on the Repositories screen.
- Sprints (`views/SprintsView.vue`, `SprintView.vue`, `SprintReportView.vue`, `components/sprints/`): `/sprints` lists `GET /api/sprints` (number, state, dates, repositories, sprint and repository warnings) with "Start a sprint" when no sprint is active, else "Close Sprint N"; the planned SP (planned tasks) and Done SP (every task, Not planned part shown apart, `-` until a closing) of each row are summed from its `GET /api/sprints/:number/report`, three reports at a time, and no more once the screen is left. `/sprints/:number` shows the report rows as task cards (status at start → at end, SP values, relevant comments) with the mismatches of `GET /api/sprints/:number/consistency` and the report warnings, each message once. `/sprints/:number/report` is the meeting report table of the whole sprint (project, issue, title, type, status at end, expected status, comments; no story points, assignee or status at start: the sprint screen has them), sorted on the column whose header was clicked (again for the reverse order), a Not planned task expecting `-`, never the Definition of Done. Projects and types are pills tinted by `valueTones` (one tint per distinct value, in alphabetical order), statuses by their status tone. Only the sprint screen takes the report filters (`repo`, `type`, `assignee`, `status`, one value each, empty `type` / `assignee` for none) from the URL query and sends them as is; the meeting report has none and ignores the query, and the links between both screens carry no filters.
- Development: `pnpm dev` at the root runs the API dev server (`packages/server/dev/serve.ts`, tsx on the sources, port 4242 or `KANBAI_DEV_API_PORT`, `KANBAI_FORGE=fake` with `packages/core/test/fixtures/basic-seed.json` and an in-memory configuration following the seed's repositories unless `KANBAI_CONFIG` is set) and Vite (5173, or the next free port), which proxies `/api` to the same port and rewrites the `Origin` of its own pages to the API origin.

## Testing rules

- Every service is tested against the fake forge (`@kanbai/core` `createFakeForge()`).
- Forge adapters are tested with recorded HTTP fixtures (mocked `fetch`), never the real network.
- Every `ForgeClient` runs the shared contract suite `describeForgeContract()` from `packages/core/test/forge-contract.ts` (imported as `@kanbai/core/test/forge-contract`, source only). The fake forge runs it on `contractSeed()`; an adapter runs it on recorded fixtures of the same world (`packages/forges/test/fixtures/<forge>/contract-world.json`).
- UI components: Vitest + `@vue/test-utils`. Journeys: Playwright against `kanbai serve` started with `KANBAI_FORGE=fake` and `KANBAI_FAKE_SEED=<json file>`.
- Journeys live in `e2e/` (private workspace package `@kanbai/e2e`), run by `pnpm e2e` after `pnpm build`, on Chromium in the light theme; CI runs them in a job of its own and uploads the HTML report when they fail. The `kanbai` fixture (`e2e/tests/fixtures.ts`) starts one `kanbai serve --no-open --port 0` per test, built CLI from `packages/cli/dist`, with its own seed (`e2e/tests/seeds.ts`, written to a JSON file) and configuration file, so tests are independent and run in parallel. It also sets `baseURL`.
- What other users do on the forge goes through test-only routes under `/api/fake` (`packages/server/src/routes/fake.ts`), mounted by `createApp` only when `services.mode` is `fake` (`Services.fakeForges` is undefined in real mode): in real mode they are the JSON 404 of unknown API routes. `POST /api/fake/tasks/<host>/<repository path>/<number>/reactions` with `{ "user": "bob" }` adds the 👍 of `user`, one second of fake clock after the last change so that it counts as an approval, and clears the read cache of the repository. They are not part of `AppType`.
- A task is done when `pnpm lint`, `pnpm typecheck`, `pnpm test` and `pnpm build` pass at the root.
