# KanbAI user guide

KanbAI is a Kanban and sprint tool built on GitHub and GitLab issues. It runs on your machine and
stores only the list of repositories you follow: every task is an issue, and what you see is what
the forge says. This guide covers installing KanbAI, preparing a repository and working with it.
For AI agents, see [`agent-guide.md`](agent-guide.md); for the CLI contract, [`cli.md`](cli.md).

## Install

You need Node.js 24 or later.

KanbAI is not published on npm yet. Build the package from this repository and install the
tarball:

```bash
corepack enable                       # Node 25+: npm install --global corepack first
pnpm install && pnpm build
cd packages/cli && pnpm pack          # kanbai-<version>.tgz
npm install --global ./kanbai-<version>.tgz
kanbai --version
```

Then start the web UI, or use the CLI:

```bash
kanbai serve                          # http://127.0.0.1:4242, opened in the browser
kanbai serve --port 8080 --no-open    # another port, browser left closed
kanbai --help
```

`kanbai serve` listens on `127.0.0.1` only. It acts with your forge login, so it refuses requests
from other hosts and cross-site requests. It runs until you press Ctrl+C.

> The web UI is being built. On `main`, the Repositories screen works; the Backlog, Kanban,
> Sprints, task and report screens show a placeholder for now. The CLI covers repositories and
> tasks (list, read, create, start, comment, block).

## Log in to the forge

KanbAI never stores tokens. It asks the official forge CLI for one each time it needs it, so log
in with that CLI once per host:

| Forge                            | CLI                                         | Login                               |
| -------------------------------- | ------------------------------------------- | ----------------------------------- |
| GitHub, GitHub Enterprise Server | [`gh`](https://cli.github.com/)             | `gh auth login --hostname <host>`   |
| GitLab.com, self-managed GitLab  | [`glab`](https://gitlab.com/gitlab-org/cli) | `glab auth login --hostname <host>` |

`<host>` is `github.com`, `gitlab.com`, or your own server. When a login is missing or expired,
KanbAI prints the exact command to run. `KANBAI_TOKEN_<HOST>` (for example
`KANBAI_TOKEN_GITHUB_COM`) gives a token directly instead.

## Prepare a repository: `.kanbai.yaml`

A repository can be followed only when its default branch has a valid `.kanbai.yaml` at the root.
It lists the task types and their rules:

```yaml
version: 1
types:
  feature-development: { approvals: 2, storyPoints: required }
  bugfix: { approvals: 1, storyPoints: optional }
  documentation: { approvals: 0, storyPoints: optional }
```

- A type key is lowercase kebab-case (`technical-debt`). At least one type.
- `approvals`: how many 👍 a task of this type needs to be Ready for work (0 or more).
- `storyPoints`: `required` (a task needs an estimate to enter a sprint) or `optional`.
- Unknown keys are errors, so a typo is reported instead of ignored.
- A change applies as soon as it reaches the default branch.

When the file is missing or invalid, KanbAI says why and prints a default file with eight types
(feature development, bugfix, technical debt, documentation, domain support, technical support,
migration, deployment), each with 2 approvals. Story points are optional for bugfix, domain support
and technical support, and required for the other types. Commit it, adjust it, and follow the
repository again.

## Follow repositories

One KanbAI project is one repository. Follow as many as you like; the backlog and sprints span
all of them.

```bash
kanbai repo add https://github.com/acme/api
kanbai repo add https://gitlab.example.com/group/sub/web --forge gitlab
kanbai repo list
kanbai repo remove acme/api
```

`--forge github|gitlab` is required for hosts other than `github.com` and `gitlab.com`. The
Repositories screen of the web UI does the same.

Following a repository creates the labels KanbAI needs (below) when they are missing. When a
label exists with another case (`Blocked` instead of `blocked`), KanbAI warns: rename it on the
forge.

The list of followed repositories and your team (below) are the only things KanbAI saves, in
`~/.config/kanbai/config.json` (`$XDG_CONFIG_HOME/kanbai/config.json` when set,
`%APPDATA%\kanbai\config.json` on Windows, or the file named by `KANBAI_CONFIG`).

## Repositories shared by several teams

When several teams work in one repository, declare them in its `.kanbai.yaml`:

```yaml
version: 1
types:
  bugfix: { approvals: 1, storyPoints: optional }
teams: [api, web]
```

Each task then carries one `team:<key>` label (`team:api`), created by KanbAI like the type
labels. Pick your team once, on the Repositories screen or with `kanbai team api`:

- the backlog, the Kanban, the sprint selection and `kanbai list` / `backlog` hide the tasks of
  the other teams of that repository;
- a task without team label, with several, or with a team the file does not declare stays
  visible to everyone, flagged "needs attention", and is not Ready until it has one team;
- the tasks you create get your team's label (choose another one in the New task dialog or with
  `kanbai create --team`); change the team of a task in its side panel or with
  `kanbai edit --team`;
- your sprints are your team's: their milestones are titled `Sprint <N> · <team>`, numbered apart
  from the other teams' sprints, and a task of another team cannot enter them.

A team key is written the same way in every repository: it names one team everywhere. Without a
team, nothing is hidden and sprints are titled `Sprint <N>`. `kanbai team --clear` removes yours.

## Tasks and labels

A task is an open or closed issue (not a pull or merge request). KanbAI creates issues with this
body; you can edit it on the forge:

```markdown
<!-- kanbai:task v1 -->
## Description

What to do and why.

## Definition of Done

- [ ] First verifiable criterion
- [ ] Second verifiable criterion
```

The rest comes from labels:

| Label                                                                   | Meaning                                                        |
| ----------------------------------------------------------------------- | -------------------------------------------------------------- |
| `type:<key>`                                                            | Task type, a key of `.kanbai.yaml`                             |
| `priority:critical`, `priority:high`, `priority:normal`, `priority:low` | Priority; `normal` when missing                                |
| `sp:<number>`                                                           | Estimate in story points (`sp:0.5`, `sp:3`), created on demand |
| `status:in-progress`                                                    | In progress                                                    |
| `ready`                                                                 | Ready for work. Set and removed by KanbAI                      |
| `blocked`                                                               | Blocked, whatever the status                                   |
| `abandoned`                                                             | Closed without being done                                      |

Status: an open issue is **To do**, or **In progress** with `status:in-progress`; a closed issue
is **Done**, or **Abandoned** with `abandoned`. A merged pull/merge request that says
`Closes #12` closes the issue, so the task becomes Done.

The backlog is every open task of every followed repository, sorted by priority (critical first),
then oldest first.

## Approvals and Ready for work

An approval is a 👍 reaction on the issue, given on the forge or with the Approve button of the
task screen. Remove it to withdraw it. Anyone may approve, the issue author included.

Approvals count only when given **after the last content change**: creation, a title or body edit
(ticking a Definition of Done checkbox included), or a change of the `sp:*` label. When older 👍
exist, KanbAI posts once an `Approvals reset` comment asking people to approve again.

A task is **Ready for work** when it is open, not blocked, has a Definition of Done section, has
exactly one known type, and has at
least the approvals its type asks for. KanbAI keeps the `ready` label in line each time it reads
the task. Only Ready tasks can enter a sprint.

## Sprints

A sprint is a milestone titled `Sprint <N>` (`Sprint <N> · <team>` when you have a team), in
every repository that has tasks in it. N is global across your repositories and counted per team:
the next sprint is the highest N of your team found in any followed repository, plus one. Only
one sprint of a team is active at a time.

- **Start**: pick Ready tasks and their planned story points. KanbAI creates the milestones,
  attaches the issues and posts a `KanbAI · Sprint N · start` comment on each. It asks for
  confirmation when tasks have no estimate, or when the planned total is more than 10 % off the
  average of the last four sprints.
- **During the sprint**: a task added later gets an `added` comment and counts as Not planned.
- **Close**: for each task, enter the Done and Remaining story points, and a comment when the
  total differs from the estimate. KanbAI posts a `closing` comment on each issue, writes a
  summary in each milestone description and closes the milestones.
- **History and reports**: capacity and the meeting report are read back from those comments.

The sprint screens of the web UI are being built; the rules above are implemented in
`@kanbai/core`.

## When someone edits things on the forge

The forge is the authority. KanbAI reads what is there and never refuses to show a task because
it changed outside KanbAI. It warns instead:

- **Conflicting labels** (two `type:*`, an unknown type, two priorities, an invalid `sp:*`) or a
  missing Definition of Done section flag the task as needing attention. Fix the labels on the
  forge.
- **Several assignees** (possible on GitHub): KanbAI shows the first and warns.
- **A body or title edit** resets approvals, as above.
- **Milestones**: an issue attached to the sprint milestone by hand is Not planned. Another
  `Sprint <N>` left open, or milestones of the active sprint that disagree, raise a warning.
- **Generated comments** (`**KanbAI · …** (generated by KanbAI…)`) are records: KanbAI parses them
  back. Do not edit them; an edited one is reported as corrupted. The milestone summary is a
  second copy, and KanbAI warns when both disagree.

KanbAI reads the forge when a screen opens and caches what it read. Press **Refresh** (or call
`POST /api/refresh`) after editing on the forge; there is no polling.
