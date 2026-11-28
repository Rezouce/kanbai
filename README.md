# KanbAI

KanbAI is a local Kanban and sprint tool built on **GitHub and GitLab issues**. It stores no
tasks: every task is an issue in a repository you follow, and the forge stays the authority.
KanbAI adds what the forges lack: Ready for work (approvals with 👍), sprints as milestones,
sprint history, capacity and a meeting report.

It runs on your own machine, as a web UI on `localhost` and a `kanbai` CLI for humans and AI
agents. It only uses features available on both GitHub and GitLab Free.

> KanbAI v2 is a rewrite in TypeScript. The v1 Symfony application is kept on the branch
> [`legacy/symfony`](https://github.com/Rezouce/kanbai/tree/legacy/symfony).

- Architecture, stack and packages: [`docs/architecture.md`](docs/architecture.md)
- Labels, issue template, approvals, sprints and generated comments:
  [`docs/forge-conventions.md`](docs/forge-conventions.md)
- Instructions for coding agents: [`AGENTS.md`](AGENTS.md)

## Prerequisites

- Node.js 24 or later, with Corepack: `corepack enable`. Node 25 and later no longer bundle
  Corepack; install it first with `npm install -g corepack`.
- For GitHub repositories: the [`gh`](https://cli.github.com/) CLI, logged in with
  `gh auth login --hostname <host>`.
- For GitLab repositories: the [`glab`](https://gitlab.com/gitlab-org/cli) CLI, logged in with
  `glab auth login --hostname <host>`.

KanbAI never stores tokens. It asks `gh` / `glab` for them at runtime.

## Install

KanbAI is not published on npm yet. Build the package and install the tarball:

```bash
pnpm install && pnpm build
cd packages/cli && pnpm pack          # kanbai-<version>.tgz
npm install --global ./kanbai-<version>.tgz

kanbai serve                          # web UI on http://127.0.0.1:4242, opened in the browser
kanbai --help                         # the CLI, for humans and agents
```

`kanbai serve --port <port>` picks another port, `--no-open` leaves the browser closed. The CLI
is documented in [`docs/cli.md`](docs/cli.md).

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

pnpm --filter @kanbai/web dev               # web app on the Vite dev server
pnpm --filter kanbai exec kanbai --version  # CLI, after pnpm build
```

The workspace has five packages under `packages/`: `core`, `forges`, `server`, `web` and `cli`
(published as `kanbai`). See [`docs/architecture.md`](docs/architecture.md).
