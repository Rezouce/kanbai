# Command-line client (`kanbai`)

`kanbai` is a command-line client of the [MCP server](mcp.md), for AI agents that have a shell
(Claude Code, Codex, ...) and for developers. It is **not a new backend**: every command calls one
MCP tool on `POST <url>/mcp`, with the same personal token, the same business rules and the same
refusals as an MCP client.

What it adds over a direct MCP call:

- files: local paths instead of base64, for uploads and downloads;
- rich text: Markdown instead of TipTap JSON;
- output: a compact, readable text by default, the raw tool result with `--json`.

Sources: `cli/` (TypeScript, Node >= 20). Unit tests: `cd cli && npm test`; integration suite against a
real server: `pwsh bin/cli-e2e.ps1`. Short version: [`cli/README.md`](../cli/README.md).
Instructions to give an agent: [`cli/AGENT.md`](../cli/AGENT.md).

## Installation

Requires Node.js 20 or later. The package (`@kanbai/cli`) is private: it is not published on a
registry, it is installed from the repository.

```bash
cd cli
npm ci
npm run build
npm install -g .          # or, from the repository root: npm install -g ./cli
kanbai --version
```

To install it on another machine, build a tarball and copy it:

```bash
cd cli && npm ci && npm run build && npm pack   # writes kanbai-cli-<version>.tgz
npm install -g ./kanbai-cli-<version>.tgz
```

Without a global install: `node cli/dist/bin.js <command>`.

## Configuration

The CLI needs two values:

- the **base URL** of Kanbai, e.g. `https://kanbai.internal` (the CLI calls `<url>/mcp`);
- your **personal MCP token**, shown read-only in the account settings of the web interface
  (`GET /api/me/settings`, field `mcpToken`; see [Authentication](mcp.md#authentication)).

Each value is taken from the first source that sets it:

1. the global option `--url <url>` / `--token <token>`;
2. the environment variable `KANBAI_URL` / `KANBAI_TOKEN`;
3. the configuration file.

```bash
kanbai config set --url https://kanbai.internal --token <your-mcp-token>
kanbai config set --url https://kanbai.example    # changes the URL only, keeps the token
kanbai config show
```

`config set` accepts `--url`, `--token` or both, and keeps the value it is not given. `config show`
prints the file path, the URL and the masked token (last 4 characters) with the source of each
value; it never prints the token.

Location of the configuration file:

| System | Path |
| --- | --- |
| `XDG_CONFIG_HOME` set | `$XDG_CONFIG_HOME/kanbai/config.json` |
| Linux, macOS | `~/.config/kanbai/config.json` |
| Windows | `%APPDATA%\kanbai\config.json` |

Outside Windows the file is written with mode `0600` (directory `0700`).

The URL must be `http` or `https`, without credentials, query string or fragment. The MCP server
only answers the host names listed in `MCP_ALLOWED_HOSTS` (see [Deployment](mcp.md#deployment-on-the-internal-network)).

## Global options

| Option | Effect |
| --- | --- |
| `--json` | Print the tool result (`structuredContent`) as indented JSON on stdout, nothing else. |
| `--url <url>` | Base URL of Kanbai. |
| `--token <token>` | Personal MCP token. Prefer `KANBAI_TOKEN` or the file: an option shows in the process list and the shell history. |
| `-V, --version` | Print the version. |
| `-h, --help` | Help of the program or of a command (`kanbai task create --help`). |

## Commands

| Command | MCP tool |
| --- | --- |
| `kanbai config set [--url <url>] [--token <token>]` | none |
| `kanbai config show` | none |
| `kanbai tasks available` | `list_available_tasks` |
| `kanbai task get <id>` | `get_task` |
| `kanbai task prepare` | `prepare_task_creation` |
| `kanbai attachment get <id> [-o <path\|dir\|->] [--force]` | `get_attachment` |
| `kanbai task create --title <t> --team <id> --type <id> --project <id> --dod <md> [--description <md>] [--file <path>]...` | `create_task` |
| `kanbai task start <id>` | `start_task` |
| `kanbai task finish <id>` | `finish_task` |
| `kanbai comment add <taskId> --message <md> [--file <path>]...` | `add_comment` |

IDs are positive integers; anything else is a usage error (code 2) and no tool is called. The rules
of each tool (who may start or finish a task, which tasks are listed, ...) are those of
[docs/mcp.md](mcp.md#tools).

### `kanbai tasks available`

Lists the tasks you can pick up: To do, unassigned, unblocked, in the active sprint of one of your
teams. One line per task: ID, status, team, type, project, story points, title.

```bash
kanbai tasks available
kanbai tasks available --json     # {"tasks": [...]}
```

An empty list prints `No task available (...)` and exits with 0.

### `kanbai task get <id>`

Shows one task: header (ID, title, status, team, type, project, story points, assignees, active
sprint, blockage, approvals), then the description and the DoD in Markdown, the comments (author,
date, content), the attachments (ID, name, type, size) and the commands available right now
(`kanbai task start <id>`, `kanbai task finish <id>`).

```bash
kanbai task get 42
```

Inline images and files of the rich text are shown as `![alt](attachment:<id>)` and
`[name](attachment:<id>)`: the ID is the argument of `kanbai attachment get`.

### `kanbai task prepare`

Lists the active projects, then your teams with their task types. These IDs are the arguments of
`task create`.

```bash
kanbai task prepare
```

### `kanbai attachment get <id>`

Downloads an attachment. Prints the written path and the metadata, never the file content.

```bash
kanbai attachment get 17                    # ./<original name>
kanbai attachment get 17 -o downloads/      # into an existing directory
kanbai attachment get 17 -o spec.pdf        # this exact path
kanbai attachment get 17 -o - > spec.pdf    # raw content on stdout
kanbai attachment get 17 --force            # overwrite an existing file
```

- Without `-o`, or with an existing directory, the file is written under its original name, cleaned
  of path separators, `..`, forbidden characters and Windows device names (`attachment-<id>` if
  nothing is left). A target ending with `/` must be an existing directory.
- An existing file is not overwritten without `--force` (code 2).
- With `--json`: the attachment metadata without `data`, plus `path`, the written file. `--json`
  and `-o -` cannot be combined (code 2).

### `kanbai task create`

Creates a To do task, unassigned, without story points, at the top of the team backlog.

```bash
kanbai task create --title "Fix the login redirect" --team 3 --type 7 --project 1 \
  --dod "- Redirects to the requested page after login
- Covered by a functional test" \
  --description @notes/login.md \
  --file logs/redirect.har
```

- `--title`, `--team`, `--type`, `--project` and `--dod` are required; get the IDs with
  `kanbai task prepare`.
- `--dod` and `--description` take Markdown (see [Markdown](#markdown)): the text itself, `@<file>`
  or `-` (stdin).
- `--file` (repeatable) adds a file that the text does not reference: it becomes a direct attachment
  of the task. Paths are relative to the current directory.
- Story points and assignees cannot be set (the tool refuses them).
- Output: `Task <id> created: <title>` and `Next: kanbai task get <id>`. With `--json`: the created
  task.

### `kanbai task start <id>`

Moves a To do task to In progress. An unassigned task gets you as assignee.

```bash
kanbai task start 42
```

### `kanbai task finish <id>`

Moves an In progress task you are assigned to to Done.

```bash
kanbai task finish 42
```

Both print `Task <id> started: In progress` (or `finished: Done`) and the assignees. A refusal (blocked task, wrong status,
outside an active sprint, ...) prints the reason on stderr and exits with 1.

### `kanbai comment add <taskId>`

Adds a comment to a task.

```bash
kanbai comment add 42 --message "Done: see the screenshot.

![result](out/result.png)"
kanbai comment add 42 --message @report.md --file coverage.xml
git log -3 --oneline | kanbai comment add 42 --message -
```

- `--message` takes Markdown: text, `@<file>` or `-` (stdin).
- `--file` (repeatable) adds files that the text does not reference. Every file, referenced or not,
  becomes an attachment of the comment.
- Output: `Comment <id> added to task <taskId>.` With `--json`: the comment.

## Markdown

Rich text (description, DoD, comment) is written in Markdown and converted to the TipTap document
the server validates. Supported:

| Markdown | Result |
| --- | --- |
| Paragraphs, `# ` to `###### ` headings | paragraph, heading |
| `- item`, `1. item` | bullet list, ordered list |
| `> quote` | blockquote |
| Fenced code block, `---` | code block, horizontal rule |
| `**bold**`, `*italic*`, `~~strike~~`, `` `code` `` | marks |
| `[text](https://...)`, `[text](mailto:...)`, `<https://...>`, bare `https://...` | link |
| A line break inside a paragraph | hard break (as in GitHub comments) |
| `![alt](path/to/image.png)` | inline image, file uploaded |
| `[name](attachment:path/to/file.pdf)` | attachment node, file uploaded |

- A local path is relative to the Markdown file for `@<file>`, otherwise to the current directory.
- Each local file is sent once per call, however often it is cited. In `task create`, a file
  referenced by the description is attached to the description, by the DoD to the DoD; a file cited
  by both is sent once and the server stores it once for each (two attachments). A file both cited
  and given with `--file` is sent once and only attached where it is cited (not to the task or
  comment a second time); a `--file` cited nowhere is attached to the task (or the comment).
- A path with spaces needs angle brackets: `[report](<attachment:my report.pdf>)`.
- `![alt](attachment:path/to/image.png)` is accepted too. Images and attachments are blocks, as in
  the web editor: a paragraph that contains one is split around it.
- Refused with a usage error (code 2), before any call: an image given by an `http(s)` URL (the
  server only stores uploaded files), a link that is not `http(s)` with a host, `mailto:` or
  `attachment:` (e.g. `javascript:`, or a relative link such as `docs/a.md`), a table (not supported by the server), a local file that cannot be read.
- Raw HTML is not interpreted: it stays as literal text. Underline has no Markdown syntax.
- An empty text is an empty document; the server decides whether it is accepted (the DoD needs
  some non-blank text, a comment needs text or a file).

Reading (`task get`) converts the other way: images and files become `![alt](attachment:<id>)` and
`[name](attachment:<id>)`.

`@<file>` and `-` are only read for Markdown options; `-` can be used by one option per call.

## Exit codes

| Code | Meaning | Output |
| --- | --- | --- |
| 0 | Success. | Result on stdout. |
| 1 | Business refusal: the tool answered `isError: true` (e.g. `Task not found.`). Nothing changed. | Tool text, as is, on stderr. |
| 2 | Usage error: missing or invalid argument, unreadable local file, Markdown that cannot be converted, missing configuration, unreadable configuration file. No tool called. | Message on stderr. |
| 3 | Server error: token refused (401), server unreachable, unexpected response, JSON-RPC error, unexpected failure. | Message on stderr. |

Script example:

```bash
if ! kanbai task start 42; then
  case $? in
    1) echo "refused, pick another task" ;;
    3) echo "server or token problem" ;;
  esac
fi
```

## CLI or MCP?

- An agent with a shell (Claude Code, Codex, a CI job): the CLI is simpler. Files and Markdown stay
  local, the output is short, and no MCP client configuration is needed.
- A client without a shell (Claude Desktop, claude.ai, IDE assistants configured for MCP only):
  use the [MCP server](mcp.md#connecting-an-agent) directly.

Both act with the same token and give the same results.

## Token security

- The token acts on your behalf: whoever has it can create tasks, comment and change statuses as
  you. It cannot be revoked by the developer.
- Keep it in the configuration file (restricted to your user) or in `KANBAI_TOKEN` from a secret
  store. Avoid `--token` on a shared machine: it shows in the process list and the shell history.
- The CLI never prints the token: `config show` masks it and error messages redact it.
- Never paste it into a task, a comment, a commit or an agent prompt.
- Use `https` outside a local machine: the token is a bearer credential.
