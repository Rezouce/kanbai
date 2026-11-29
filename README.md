# KanbAI

KanbAI is a local Kanban and sprint tool built on **GitHub and GitLab issues**. It stores no
tasks: every task is an issue in a repository you follow, and the forge stays the authority.
KanbAI adds what the forges lack: Ready for work (approvals with 👍), sprints as milestones,
sprint history, capacity and a meeting report.

It runs on your own machine, as a web UI on `localhost` and a `kanbai` CLI for humans and AI
agents. It only uses features available on both GitHub and GitLab Free.

> KanbAI v2 is a rewrite in TypeScript. The v1 Symfony application is kept on the branch
> [`legacy/symfony`](https://github.com/Rezouce/kanbai/tree/legacy/symfony).

## Documentation

- [User guide](docs/user-guide.md): install, forge login, `.kanbai.yaml`, following
  repositories, labels, approvals, sprints, edits made on the forge.
- [Agent guide](docs/agent-guide.md): how an AI agent takes, works on and finishes a task with
  the CLI. `kanbai help agents` prints it. The [`kanbai` skill](skills/kanbai/SKILL.md) points
  agents at it: install it with `npx skills add Rezouce/kanbai --skill kanbai`, or copy
  `skills/kanbai/` into the skills folder of your agent (`~/.claude/skills/` for Claude Code,
  `~/.agents/skills/` or a repository's `.agents/skills/` for agents that read that folder).
- [CLI reference](docs/cli.md): commands, exit codes and JSON output.
- [Forge conventions](docs/forge-conventions.md): labels, issue template, approvals, sprints and
  the generated comments, exactly.
- [Architecture](docs/architecture.md) and [HTTP API](docs/api.md), for contributors. Coding
  agents working on KanbAI itself read [`AGENTS.md`](AGENTS.md).

## Quick start

You need Node.js 24 or later with Corepack (`corepack enable`; Node 25 and later: run
`npm install --global corepack` first), and the forge CLI of your repositories, logged in:
[`gh`](https://cli.github.com/) (`gh auth login --hostname <host>`) for GitHub,
[`glab`](https://gitlab.com/gitlab-org/cli) (`glab auth login --hostname <host>`) for GitLab.
KanbAI never stores tokens: it asks `gh` / `glab` for them at runtime.

KanbAI is not published on npm yet. Build the package and install the tarball:

```bash
pnpm install && pnpm build
cd packages/cli && pnpm pack          # kanbai-<version>.tgz
npm install --global ./kanbai-<version>.tgz
```

Commit a `.kanbai.yaml` at the root of the repository's default branch (the task types and their
rules, see the [user guide](docs/user-guide.md#prepare-a-repository-kanbaiyaml)), then:

```bash
kanbai repo add https://github.com/acme/api   # follow it; prints a default .kanbai.yaml if missing
kanbai list --backlog                         # its open issues
kanbai serve                                  # web UI on http://127.0.0.1:4242
kanbai help agents                            # the workflow for AI agents
```

`kanbai serve --port <port>` picks another port, `--no-open` leaves the browser closed.

## Development

```bash
corepack enable
pnpm install

pnpm lint        # ESLint + Prettier check
pnpm format      # Prettier write
pnpm typecheck
pnpm test
pnpm build
pnpm smoke       # pack, install and run the kanbai package (after pnpm build)
pnpm e2e         # Playwright journeys on the fake forge (after pnpm build)

pnpm --filter @kanbai/web dev               # web app on the Vite dev server
pnpm --filter kanbai exec kanbai --version  # CLI, after pnpm build
```

The workspace has five packages under `packages/`: `core`, `forges`, `server`, `web` and `cli`
(published as `kanbai`). See [`docs/architecture.md`](docs/architecture.md).

## License

KanbAI is released under the [MIT License](LICENSE).
