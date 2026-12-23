---
name: kanbai
description: Take, work on and finish KanbAI tasks with the `kanbai` CLI. A KanbAI task is a GitHub or GitLab issue of a repository that has a `.kanbai.yaml`. Use it when the user asks you to pick the next task, work on a task given as `<repo-path>#<number>` (`acme/api#12`), report progress on a task, block or unblock it, create tasks or look at the backlog or the sprint, or mentions KanbAI.
---

# KanbAI tasks

KanbAI tracks tasks as issues on GitHub or GitLab. You read and change them with the `kanbai`
CLI. KanbAI stores nothing else: the forge is the authority.

## 1. Check the CLI

```bash
kanbai --version
```

When the command is missing, stop and tell the user: KanbAI must be installed (see its README),
and `gh` (GitHub) or `glab` (GitLab) logged in. Do not install it yourself.

## 2. Read the agent guide of this version

```bash
kanbai help agents
```

It prints the workflow, the commands and the rules that match the installed CLI. Read it in full
before your first `kanbai` command of the session and follow it. It wins over this skill when
they differ.

## 3. Rules you must not miss

- Run every command with `--json` and read stdout as one JSON document. Never parse the text
  output.
- On an error, read `error.code` on stderr and the exit code: `1` refused (do not retry as is),
  `2` your command is wrong (fix it), `3` forge or login problem (report it to the user with
  `details.login` when present).
- `kanbai list --json` gives the tasks you may take. When `sprint` is `null`, there is nothing to
  take: say so, do not pick from the backlog.
- A task with `anomalies` in `kanbai get` needs a human first: tell the user and stop (block it
  first when you already started it, see `--next` below).
- `kanbai start` before you work. When it answers `assigned-to-someone-else`: for a task you
  picked from `kanbai list`, pick another one; for a task the user named, tell the user and stop.
  Use `--take-over` only when the user asked for it. On `already-in-progress`, another
  agent with your login may be working on the task: pick another one, or tell the user and stop, the
  same way. Use `--already-started` only when the user asked for it, or when a `start` of yours
  failed with exit code 3 and running it again without the option is refused with
  `details.assignees` empty: a task assigned to your login may be another agent's.
- To pick and start a task in one step, `kanbai start --next`: it skips the tasks other agents just
  took. Then read the task it started with `kanbai get`; if it has anomalies, block it with the
  anomaly as the reason, then tell the user and stop. On `start-incomplete` (exit code 3),
  `details.task` names a task that may be half started: start nothing else, and run
  `kanbai start <ref>` on it as said above. Two agents that start the same task at the same moment
  can still both succeed.
- Verify every Definition of Done criterion before you finish. Do not tick them on the forge.
- When you cannot go on, `kanbai block <ref> --reason "<why>"` instead of guessing.
- When you leave an In progress task for another one, `kanbai pause <ref>`; `kanbai resume <ref>`
  when you come back. KanbAI tracks working hours while the task is In progress, unpaused and
  unblocked.
- Finish with a pull/merge request whose description contains `Closes #<number>`. Never close
  the issue yourself, and do not use `kanbai done` unless the user asked for it.
- Never edit KanbAI's generated comments, its labels (`ready`, `status:in-progress`, `blocked`,
  `paused`, `abandoned`) or the `Sprint <N>` milestones. Change the type, priority or estimate only when
  the user asked for it, with `kanbai edit <ref> --type … --priority … --story-points …`.
- Sprints are started and closed by people in the web UI. Add a task to the active sprint
  (`kanbai sprint add`) only when the user asked for it.

## 4. Report to the user

When you stop, give the task reference, its status, the pull/merge request link, the criteria
that are not met and why, and any block you set.
