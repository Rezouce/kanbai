# Kanbai CLI: instructions for agents

Copy this section into the `AGENTS.md` / `CLAUDE.md` of a project, or load it as a skill.
Full reference: `docs/cli.md` of the Kanbai repository.

## Kanbai tasks

Kanbai tasks are read and updated with the `kanbai` command. It is already configured
(`kanbai config show` checks it). Never print, log or paste the MCP token, and never pass it with
`--token` in a command you show.

### Workflow

1. Find a task: `kanbai tasks available` (To do, unassigned, in an active sprint of your teams).
2. Read it: `kanbai task get <id>`. Read the description, the DoD and the comments. The last lines
   list the commands available now.
3. Take it: `kanbai task start <id>` (you become the assignee).
4. Do the work. Download the files you need: `kanbai attachment get <attachmentId> -o <dir>/`.
5. Report: `kanbai comment add <id> --message @report.md` (what was done, how it was checked,
   anything left).
6. Close it: `kanbai task finish <id>`, only when the DoD is met.

New task: `kanbai task prepare` gives the project, team and type IDs, then
`kanbai task create --title "..." --team <id> --type <id> --project <id> --dod @dod.md [--description @desc.md]`.

### Rules

- Parse with `--json` (raw tool result on stdout); the default text output is for reading.
- Long Markdown goes in a file passed as `@<file>`, not in a quoted argument. `-` reads stdin.
- Images: `![alt](relative/path.png)`. Other files: `[name](attachment:relative/path.pdf)`.
  Paths are relative to the Markdown file. Extra files: `--file <path>` (repeatable). Citing the
  same file in the description and the DoD is fine: it is sent once.
- No tables, no images by URL, no relative links (`[x](docs/a.md)`): refused with code 2. Raw HTML
  stays plain text.
- A path with spaces: `[name](<attachment:my file.pdf>)`.
- In `task get`, `attachment:<id>` links give the ID for `kanbai attachment get <id>`.

### Exit codes

| Code | Meaning | What to do |
| --- | --- | --- |
| 0 | Success | Continue. |
| 1 | Business refusal (stderr has the reason, nothing changed) | Read the reason; do not retry unchanged. |
| 2 | Usage error (argument, local file, Markdown, missing config) | Fix the command. |
| 3 | Server, token or connection error | Stop and tell the user; do not try to fix the token. |
