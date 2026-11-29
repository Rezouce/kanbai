# KanbAI CLI

`kanbai` calls the `@kanbai/core` services directly: no server needs to run. It is written for
humans (text output) and for AI agents (`--json`). The contract below (commands, exit codes, JSON
shapes) is stable; fields are only ever added. The text output is for humans and may change.

Implemented in `packages/cli/src/`. The JSON shapes are TypeScript types exported from `kanbai`
(`packages/cli/src/output.ts`); the types they reference (`TaskDetail`, `BacklogItem`,
`RepoWarning`, `FollowedRepository`, …) are the ones of `@kanbai/core`. The workflow an agent
follows with these commands is in [agent-guide.md](agent-guide.md), also printed by
`kanbai help agents`.

`packages/cli/src/docs.test.ts` checks that the commands and flags of the headings below, and the
`kanbai` commands of the agent guide, are the ones `kanbai --help` lists.

## Conventions

- **Task reference**: `<repo-path>#<number>` (`acme/api#12`, `group/sub/web#7`). Prefix it with
  `<host>/` (`gitlab.example.com/group/sub/web#7`) only when two followed repositories share the
  path; otherwise the CLI exits 2 with `ambiguous-repo`. Hosts and paths compare
  case-insensitively.
- **Repository** (`--repo` of `create` and `list --backlog`, `repo remove`): its path, its host and path, or a repository URL.
- **`--json`** on every command: stdout is then one JSON document, pretty-printed. Warnings are in
  the document, not on stderr.
- **Errors**: on stderr. With `--json`, one line `{"error":{"code":"...","message":"...","details":...}}`
  (`CliErrorOutput`); `details` depends on the code, `null` when there is nothing more.
- **No finish command.** An agent finishes a task by opening a pull/merge request whose
  description contains `Closes #<number>`; merging it closes the issue, which makes the task Done.
  `kanbai --help`, `kanbai list` and `kanbai start` say so.

### Exit codes

| Code | Meaning                                                                                                                                                                                                                                                                             |
| ---- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `0`  | Success.                                                                                                                                                                                                                                                                            |
| `1`  | Business refusal: the code of the service (`missing-rules`, `not-followed`, `task-not-found`, `assigned-to-someone-else`, `already-blocked`, `unknown-type`, …), or `label-case-conflict`.                                                                                          |
| `2`  | Usage error: `usage` (commander errors, missing or conflicting options), `invalid-ref`, `invalid-repo`, `invalid-repo-url`, `ambiguous-repo`, `file-unreadable`, `invalid-forge-mode`, `invalid-fake-seed`, `invalid-config`, `port-in-use`, `port-unavailable`, `web-app-missing`. |
| `3`  | Forge or authentication error (`forge-auth`, `forge-rate-limit`, `forge-not-found`, `forge-error`), or `internal-error` for anything unexpected (secrets redacted from the message).                                                                                                |

`forge-auth` details carry `login`, the command to run (`gh auth login --hostname <host>` /
`glab auth login --hostname <host>`), when logging in again is the fix.

### Environment

| Variable              | Effect                                                                                                                 |
| --------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| `KANBAI_CONFIG`       | Configuration file (the followed repositories). See [architecture.md](architecture.md#user-configuration).             |
| `KANBAI_TOKEN_<HOST>` | Token for a host, instead of `gh` / `glab`.                                                                            |
| `KANBAI_FORGE`        | `real` (default) or `fake`.                                                                                            |
| `KANBAI_FAKE_SEED`    | With `KANBAI_FORGE=fake`: JSON seed of the in-memory fake forge (`FakeForgeSeed`). Writes last as long as the command. |

## Commands

### `kanbai repo add <url> [--forge github|gitlab]`

Follows a repository. `--forge` is required for hosts other than `github.com` and `gitlab.com`.
Prints `RepoAddOutput`:

```ts
interface RepoAddOutput {
  repo: RepoRef; // as saved, path spelled the way the forge returns it
  alreadyFollowed: boolean;
  rules: RepoRules;
  labels: ProvisionLabelsResult; // { created, caseConflicts }
}
```

A repository without `.kanbai.yaml` is refused (exit 1, `missing-rules`): the text output prints
where to commit the file (root of the default branch) and the default `.kanbai.yaml`; with
`--json`, `details` carries `file`, `defaultBranch` and `defaultRules`. An invalid file is refused
with `invalid-rules`, `details.errors` listing the problems.

### `kanbai repo list`

`RepoListOutput`: `{ repos: FollowedRepository[] }`, in configuration order, each with its display `name` (null when none) and its rules
read again: `{ status: 'ok', rules }`, `missing-rules` (with `file`, `defaultBranch` and
`defaultRules`), `invalid-rules` (with `errors`) or
`unreachable` (with `message`).

### `kanbai repo remove <repo>`

`RepoRemoveOutput`: `{ repo: RepoRef }`. Refused with `not-followed`.

### `kanbai list`

The tasks an agent may take: To do, unassigned, not blocked tasks of the active sprint, in backlog
order. `AvailableTasksOutput`:

```ts
interface AvailableTasksOutput {
  sprint: number | null; // null: no active sprint, items is empty
  items: BacklogItem[];
  warnings: RepoWarning[];
  finish: string; // how to finish a task
}
```

### `kanbai list --backlog [--repo …] [--type …] [--priority …] [--status …] [--ready | --no-ready] [--blocked | --no-blocked]`

Every open task of every readable followed repository, in backlog order. Each filter can be
repeated or given comma-separated values (`--priority high,critical`); values of one filter
combine with "or", filters with "and". `--priority`: `critical`, `high`, `normal`, `low`.
`--status`: `todo`, `in-progress` (the backlog holds open tasks only). Filters without `--backlog` exit 2.
`BacklogOutput`: `{ items: BacklogItem[]; warnings: RepoWarning[] }`.

Repositories that cannot be read are reported in `warnings` (on stderr in text mode), never as
an error.

### `kanbai get <ref>`

`TaskOutput`: `{ task: TaskDetail; warnings: RepoWarning[] }`, the full detail (description,
Definition of Done criteria, comments with parsed KanbAI records, approvers, block history, sprint
history, closing pull/merge requests). The text output prints the title, status, labels
(type, priority, estimate, blocked, ready), assignee, milestone, approvals, Ready for work,
anomalies, description, the Definition of Done as a checklist and the comments.

### `kanbai create --repo <repo> --title <t> --type <key> [--priority p] [--story-points n] [--description <md> | --description-file <path>] [--dod <criterion>… | --dod-file <path>]`

Creates a task. The Definition of Done is optional, from `--dod` (repeatable) or `--dod-file`, not both: without it the body has no Definition of Done section, so the task needs attention and is not Ready until one is added. A `--dod-file`
holds either one criterion per line (blank lines ignored, a leading list marker such as `- ` or `1. ` removed), or a Markdown checklist: when the file
has checkbox items (`- [ ] …`, `* [x] …`, `1. [ ] …`), only those are criteria, as written (a
ticked item stays ticked), and its other lines are ignored. File paths are relative to the
current directory. Prints `TaskOutput` for the new task. Refusals: `unknown-type`,
`invalid-title`, `invalid-story-points`, …

### `kanbai start <ref> [--take-over]`

Moves the task to In progress and assigns it to the current user. Refused with
`assigned-to-someone-else` when someone else is assigned, unless `--take-over`. `StartOutput`:
`TaskOutput` plus `finish`, how to finish this task (`Closes #<number>`).

### `kanbai comment <ref> (--body <md> | --body-file <path>)`

Posts a Markdown comment. `TaskOutput`. Refused with `empty-comment`.

### `kanbai block <ref> --reason <text>` / `kanbai unblock <ref>`

Posts the `KanbAI · Blocked` comment and adds `blocked` / removes `blocked` and posts
`KanbAI · Unblocked`. `TaskOutput`. Refused with `already-blocked`, `not-blocked`,
`reason-required`.

### `kanbai approve <ref> [--withdraw]`

Approves the task with your 👍 (the user of the `gh` / `glab` login). A 👍 you gave before the last
content change no longer counts: it is removed and given again. `--withdraw` removes your 👍.
`TaskOutput`; the text output gives the approvals count (`Approved acme/api#12 (1/2 approvals).`).

### `kanbai serve [--port 4242] [--no-open]`

Starts the local server (the JSON API and the web UI) on `127.0.0.1` only, prints its URL and
opens it in the browser, unless `--no-open`. `--port 0` picks a free port. It runs until the
process stops (Ctrl+C). With `--json`, once the server listens, stdout gets `ServeOutput`:

```ts
interface ServeOutput {
  url: string; // http://127.0.0.1:<port>
  port: number;
  forge: 'real' | 'fake';
}
```

The web app is the one built into the package (`dist/web`). Exits 2 with `port-in-use` when the
port is taken (the message suggests `--port`), `port-unavailable` when it needs privileges,
`web-app-missing` when the package has no built web app (run from the sources without
`pnpm build`), `usage` on a port that is not a number from 0 to 65535. A browser that cannot be
opened is not an error: the URL is printed. The server reads the same environment variables as
the other commands; with `KANBAI_FORGE=fake`, the fake forge's writes last as long as the server.

### `kanbai help [topic…]`

`kanbai help` prints the same text as `kanbai --help`, and `kanbai help` followed by a command
the same as that command's `--help` (`kanbai help repo add` as `kanbai repo add --help`). `kanbai help agents` prints the agent guide
([agent-guide.md](agent-guide.md)) as Markdown. With `--json`, `HelpOutput`:

```ts
interface HelpOutput {
  topic: string | null; // 'agents', a command ('repo add'), null for the program
  text: string; // Markdown for 'agents', the help text otherwise
}
```

An unknown topic exits 2 with `usage`.
