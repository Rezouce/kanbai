# @kanbai/cli

`kanbai`: command-line client of the Kanbai MCP server, for AI agents with a shell. Same token,
same rules as MCP; Markdown and local files instead of TipTap JSON and base64.

Full documentation: [`docs/cli.md`](../docs/cli.md). Instructions for an agent: [`AGENT.md`](AGENT.md).

## Install

Node.js 20 or later. The package is private (not on a registry).

```bash
cd cli
npm ci && npm run build
npm install -g .        # or npm pack, then npm install -g ./kanbai-cli-<version>.tgz
```

## Configure

Get your MCP token from the account settings of Kanbai, then:

```bash
kanbai config set --url https://kanbai.internal --token <your-mcp-token>
kanbai config show      # token masked
```

Priority: `--url`/`--token` > `KANBAI_URL`/`KANBAI_TOKEN` > config file
(`$XDG_CONFIG_HOME/kanbai/config.json`, `~/.config/kanbai/config.json`, `%APPDATA%\kanbai\config.json`).

## Commands

```text
kanbai tasks available
kanbai task get <id>
kanbai task prepare
kanbai task create --title <t> --team <id> --type <id> --project <id> --dod <md> [--description <md>] [--file <path>]...
kanbai task start <id>
kanbai task finish <id>
kanbai comment add <taskId> --message <md> [--file <path>]...
kanbai attachment get <id> [-o <path|dir|->] [--force]
kanbai config set [--url <url>] [--token <token>]
kanbai config show
```

- `--json` (global): raw tool result as JSON.
- Markdown options (`--dod`, `--description`, `--message`): text, `@file` or `-` (stdin).
- Exit codes: 0 success, 1 business refusal, 2 usage error, 3 server/auth/connection error.

## Develop

```bash
npm test            # vitest
npm run type-check
npm run build       # dist/
node dist/bin.js --help
```

Integration suite against a real Kanbai server (from the repository root): `pwsh bin/cli-e2e.ps1`.
