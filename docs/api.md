# KanbAI JSON API

The local server started by `kanbai serve` answers on `http://127.0.0.1:<port>` (default 4242).
The web app calls it through the typed client `hc<AppType>` (`packages/web/src/api.ts`). Routes are
in `packages/server/src/app.ts` and `packages/server/src/routes/`.

## Conventions

- **Origin.** Requests must be sent to `127.0.0.1:<port>` or `localhost:<port>`. Every method other
  than GET and HEAD needs `Origin: http://127.0.0.1:<port>` (or the `localhost` one). Otherwise:
  403 `forbidden-host` / `forbidden-origin`.
- **Bodies** are JSON (`Content-Type: application/json`). Routes that take a body require one, `{}`
  included, and refuse fields they do not know.
- **Errors** are `{ "error": { "code", "message", "details" } }`. `message` is English and can be
  shown as is.

| Status | When                                                                                                                                                                                                                                                                                                                                                                                              |
| ------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 400    | `invalid-request`: params, query or body do not match the route schema. `details.issues` lists `{ path, message }`, `path` starting with `param.`, `query.` or `json.` (`query.priority.1` is the second `priority` value). Unknown parameters and body fields are refused (a typo is never ignored), and so is a body route called without a JSON `Content-Type`. `bad-request`: malformed JSON. |
| 404    | `task-not-found`: the repository has no issue with that number. `not-found`: no such route (a task number that is not a positive integer included).                                                                                                                                                                                                                                               |
| 409    | A refusal that conflicts with the current state: `not-followed`, `unknown-repo`, `assigned-to-someone-else`, `already-blocked`, `not-blocked`, `label-case-conflict`.                                                                                                                                                                                                                             |
| 422    | A refusal of the request as written: `forge-required`, `forge-mismatch`, `repo-not-found`, `missing-rules`, `invalid-rules`, `invalid-repo-url`, `invalid-title`, `unknown-type`, `dod-required`, `invalid-story-points`, `invalid-priority`, `invalid-assignee`, `reason-required`, `empty-comment`.                                                                                             |
| 401    | `forge-auth`: the forge refused the token, or `gh` / `glab` could not give one. `details.login` is the command to run when logging in is the fix.                                                                                                                                                                                                                                                 |
| 429    | `forge-rate-limit`, with `Retry-After` when the forge gave a reset time.                                                                                                                                                                                                                                                                                                                          |
| 502    | `forge-error`: any other forge failure. 500 `invalid-config` / `internal-error` for local problems.                                                                                                                                                                                                                                                                                               |

### Repositories and tasks in URLs

A repository is `/<host>/<path>`, its path **with its slashes, unencoded**; a task adds its issue
number: `/<host>/<path>/<number>`. Actions come after the number.

```
/api/repos/github.com/acme/api
/api/tasks/github.com/acme/api/12
/api/tasks/gitlab.example.com/group/sub/web/7/start
/api/tasks/gitlab.example.com:8443/group/web/7
```

Nested GitLab groups need no encoding, and the typed client fills the `:path{.+}` parameter with
the path as is. The issue number is the last segment before the action and must be a positive
integer, so a repository segment named like an action (`group/start`) is never read as one. Hosts
and paths compare case-insensitively. The forge kind is not in the URL: the repository must be
followed, and its kind is read from the configuration. A repository that is not followed is
refused with 409 `not-followed`.

### Task bodies

Every route that reads or writes one task answers `{ "task": TaskDetail, "warnings": RepoWarning[] }`,
the task as read from the forge right after the write (Ready for work brought in line). `TaskDetail`
is the backlog item plus the content and history:

```json
{
  "task": {
    "ref": "acme/api#12",
    "repo": { "forge": "github", "host": "github.com", "path": "acme/api" },
    "number": 12,
    "title": "Fix the login",
    "url": "https://github.com/acme/api/issues/12",
    "createdAt": "2026-11-01T09:00:00Z",
    "updatedAt": "2026-11-03T10:00:00Z",
    "status": "in-progress",
    "blocked": false,
    "type": "bugfix",
    "priority": "high",
    "estimate": 3,
    "assignee": { "login": "me", "name": "Me", "avatarUrl": "https://…" },
    "milestone": "Sprint 4",
    "ready": true,
    "readyReasons": [],
    "approvals": { "valid": 2, "stale": 0, "required": 2 },
    "anomalies": [],
    "authorLogin": "alice",
    "description": "Some context.",
    "definitionOfDone": {
      "text": "- [ ] It works",
      "criteria": [{ "text": "It works", "checked": false }]
    },
    "comments": [],
    "approvers": { "valid": [], "stale": [] },
    "blockHistory": [],
    "sprintHistory": [],
    "closingChangeRequests": []
  },
  "warnings": []
}
```

Later examples show `{ "task": { … }, "warnings": [] }` for that body.

## Server

### `GET /api/health`

```json
{ "ok": true, "name": "KanbAI", "mode": "real" }
```

### `GET /api/me`

The current user of every followed host. One host failing does not hide the others.

```json
{
  "hosts": [
    { "ok": true, "forge": "github", "host": "github.com", "user": { "login": "me", "name": "Me", "avatarUrl": "https://…" } },
    { "ok": false, "forge": "gitlab", "host": "gitlab.example.com", "error": { "code": "forge-auth", "message": "…", "details": { "login": "glab auth login --hostname gitlab.example.com" } } }
  ]
}
```

### `POST /api/refresh`

Forgets every cached forge read (tasks, rules, tokens). Body: none.

```json
{ "ok": true }
```

## Repositories

### `GET /api/repos`

Followed repositories, in configuration order, with their rules read again.

```json
{
  "repos": [
    {
      "repo": { "forge": "github", "host": "github.com", "path": "acme/api" },
      "rules": { "status": "ok", "rules": { "version": 1, "types": { "bugfix": { "approvals": 2, "storyPoints": "required" } } } }
    },
    {
      "repo": { "forge": "gitlab", "host": "gitlab.example.com", "path": "group/web" },
      "rules": { "status": "missing-rules", "file": ".kanbai.yaml", "defaultBranch": "main", "defaultRules": "# KanbAI repository rules.\nversion: 1\n…" }
    }
  ]
}
```

`rules.status` is `ok`, `missing-rules` (with the `file` to commit at the root of
`defaultBranch` and its default content `defaultRules`), `invalid-rules` (with `errors`, each
prefixed with the YAML path of the faulty value: `types.bugfix.approvals: …`) or `unreachable`
(with `message`).

### `POST /api/repos`

Follows a repository. `url` accepts what a user pastes (`https://github.com/acme/api`,
`git@github.com:acme/api.git`, `gitlab.example.com/group/sub/web`). `forge` (`github` | `gitlab`) is
required for hosts other than github.com and gitlab.com.

```json
{ "url": "https://gitlab.example.com/group/sub/web", "forge": "gitlab" }
```

201 when newly followed, 200 when already followed:

```json
{
  "repo": { "forge": "gitlab", "host": "gitlab.example.com", "path": "group/sub/web" },
  "rules": { "version": 1, "types": { "bugfix": { "approvals": 2, "storyPoints": "required" } } },
  "alreadyFollowed": false,
  "labels": {
    "created": [{ "name": "type:bugfix", "color": "#1d76db", "description": "…" }],
    "caseConflicts": []
  }
}
```

Refusals: 422 `invalid-repo-url`, `forge-required`, `forge-mismatch`, `repo-not-found`,
`invalid-rules`, and `missing-rules`, whose details carry the file to commit:

```json
{
  "error": {
    "code": "missing-rules",
    "message": "gitlab.example.com/group/sub/web has no .kanbai.yaml. Commit this file at the root of its default branch (main), then follow it again.",
    "details": {
      "repo": { "forge": "gitlab", "host": "gitlab.example.com", "path": "group/sub/web" },
      "file": ".kanbai.yaml",
      "defaultBranch": "main",
      "defaultRules": "# KanbAI repository rules.\nversion: 1\ntypes:\n  …"
    }
  }
}
```

### `DELETE /api/repos/:host/:path`

Unfollows a repository: `DELETE /api/repos/gitlab.example.com/group/sub/web`.

```json
{ "repo": { "forge": "gitlab", "host": "gitlab.example.com", "path": "group/sub/web" } }
```

Refusal: 409 `not-followed`.

## Backlog

### `GET /api/backlog`

Open issues of every followed repository with valid rules, in backlog order (priority, then oldest
first). Every parameter is optional and repeatable: values of one parameter are alternatives,
different parameters combine.

| Parameter   | Values                                                       |
| ----------- | ------------------------------------------------------------ |
| `repo`      | `acme/api` or `github.com/acme/api`, case-insensitive        |
| `type`      | a type key; empty (`type=`) for tasks without a single type  |
| `priority`  | `critical`, `high`, `normal`, `low`                          |
| `status`    | `todo`, `in-progress` (closed tasks are not in the backlog)  |
| `assignee`  | a login; empty (`assignee=`) for unassigned tasks            |
| `ready`     | `true`, `false`                                              |
| `blocked`   | `true`, `false`                                              |
| `sprint`    | sprint number: tasks of the `Sprint <N>` milestone           |
| `anomalies` | `true`: only tasks that need attention. The last value wins. |

`GET /api/backlog?status=todo&priority=critical&priority=high&assignee=`

```json
{
  "items": [
    {
      "ref": "acme/api#12",
      "repo": { "forge": "github", "host": "github.com", "path": "acme/api" },
      "number": 12,
      "title": "Fix the login",
      "status": "todo",
      "priority": "high",
      "assignee": null,
      "ready": false,
      "readyReasons": [
        { "code": "missing-approvals", "have": 1, "need": 2, "message": "…" }
      ],
      "anomalies": []
    }
  ],
  "warnings": [
    { "repo": { "forge": "gitlab", "host": "gitlab.example.com", "path": "group/web" }, "code": "missing-rules", "message": "…" }
  ]
}
```

Items have every field of `TaskDetail` up to `anomalies` (shortened above). A repository that cannot
be read becomes a warning, never an error. Refusal: 400 `invalid-request` for a value outside the
table (`priority=urgent`, `sprint=0`).

## Tasks

### `GET /api/tasks/:host/:path/:number`

`GET /api/tasks/github.com/acme/api/12` → `{ "task": { … }, "warnings": [] }`, open or closed.

Refusals: 404 `task-not-found`, 409 `not-followed`, 422 `repo-not-found`, `missing-rules`,
`invalid-rules`.

### `POST /api/tasks`

Creates an issue with the template body and the `type:*`, `priority:*` and `sp:*` labels.

```json
{
  "repo": { "host": "github.com", "path": "acme/api" },
  "title": "Fix the login",
  "type": "bugfix",
  "priority": "high",
  "description": "Users cannot log in with SSO.",
  "definitionOfDone": ["SSO login works", "A test covers it"],
  "storyPoints": 3
}
```

`priority` (default `normal`), `description` and `storyPoints` are optional. 201
`{ "task": { … }, "warnings": [] }`.

Refusals: 409 `not-followed`; 422 `invalid-title`, `unknown-type` (details `type`, `knownTypes`),
`dod-required`, `invalid-priority`, `invalid-story-points`, `invalid-rules`, `repo-not-found`.

### `PATCH /api/tasks/:host/:path/:number`

Changes the content. Fields left out are kept; a field equal to the forge's is not written, so that
approvals are not reset. Write `- [x] text` to keep a criterion checked.

```json
{ "title": "Fix the SSO login", "description": "…", "definitionOfDone": ["- [x] SSO login works", "A test covers it"] }
```

200 `{ "task": { … }, "warnings": [] }`. Refusals: 422 `invalid-title`, `dod-required`, and the
task refusals of `GET`.

### `PUT /api/tasks/:host/:path/:number/type`

`{ "type": "technical-debt" }` → 200 `{ "task": { … }, "warnings": [] }`. Refusal: 422
`unknown-type`.

### `PUT /api/tasks/:host/:path/:number/priority`

`{ "priority": "critical" }` → 200. Refusal: 422 `invalid-priority`.

### `PUT /api/tasks/:host/:path/:number/story-points`

`{ "storyPoints": 5 }`, or `{ "storyPoints": null }` to remove the estimate → 200. Refusal: 422
`invalid-story-points`.

## Workflow actions

Every action answers 200 `{ "task": { … }, "warnings": [] }` (201 for comments), and can be refused
with the task refusals of `GET`. There is no transition restriction: the forge is the authority.

| Route                                          | Body                                          | Effect                                                                                                      | Refusals                                                            |
| ---------------------------------------------- | --------------------------------------------- | ----------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------- |
| `POST /api/tasks/:host/:path/:number/start`    | `{ "takeOver": true }` or `{}`                | `status:in-progress`, reopened when closed, assigned to the current user. `takeOver` replaces someone else. | 409 `assigned-to-someone-else` (details `assignees`, `currentUser`) |
| `POST /api/tasks/:host/:path/:number/todo`     | none                                          | Removes `status:in-progress`, reopens.                                                                      |                                                                     |
| `POST /api/tasks/:host/:path/:number/done`     | none                                          | Closes as completed, removes `status:in-progress`.                                                          |                                                                     |
| `POST /api/tasks/:host/:path/:number/reopen`   | none                                          | Reopens, removes `abandoned`.                                                                               |                                                                     |
| `POST /api/tasks/:host/:path/:number/assign`   | `{ "login": "alice" }` or `{ "login": null }` | Exactly that assignee; `null` removes every assignee.                                                       | 422 `invalid-assignee`                                              |
| `POST /api/tasks/:host/:path/:number/block`    | `{ "reason": "Waiting for the API key" }`     | Posts `KanbAI · Blocked`, adds `blocked`.                                                                   | 409 `already-blocked`, 422 `reason-required`                        |
| `POST /api/tasks/:host/:path/:number/unblock`  | none                                          | Removes `blocked`, posts `KanbAI · Unblocked`.                                                              | 409 `not-blocked`                                                   |
| `POST /api/tasks/:host/:path/:number/abandon`  | `{ "reason": "Superseded by #14" }`           | Posts `KanbAI · Abandoned`, adds `abandoned`, closes as not planned.                                        | 422 `reason-required`                                               |
| `POST /api/tasks/:host/:path/:number/comments` | `{ "body": "Markdown" }`                      | Posts the comment as written. 201.                                                                          | 422 `empty-comment`                                                 |

Example: `POST /api/tasks/github.com/acme/api/12/start` with `{}`, when alice is assigned:

```json
{
  "error": {
    "code": "assigned-to-someone-else",
    "message": "acme/api#12 is assigned to alice. Take it over to start it.",
    "details": {
      "task": { "repo": { "forge": "github", "host": "github.com", "path": "acme/api" }, "number": 12 },
      "assignees": [{ "login": "alice", "name": "Alice", "avatarUrl": "https://…" }],
      "currentUser": "me"
    }
  }
}
```
