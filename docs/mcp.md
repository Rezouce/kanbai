# MCP server for AI agents

Kanbai exposes a [Model Context Protocol](https://modelcontextprotocol.io) server so that AI
agents can work on tasks. It is provided by `symfony/mcp-bundle` (Streamable HTTP transport)
and runs in the same Symfony kernel as the JSON API.

Agents that have a shell (Claude Code, Codex, ...) can use the `kanbai` command-line client
instead: it calls these tools with the same token, and takes Markdown and local files instead of TipTap
JSON and base64. See [docs/cli.md](cli.md).

## Endpoint

| | |
| --- | --- |
| URL | `https://<internal host>/mcp` (path set in `config/packages/mcp.yaml`) |
| Protocol | MCP over Streamable HTTP (JSON-RPC 2.0), `POST /mcp` |
| Server name | `kanbai` |
| Methods | `GET`, `POST`, `DELETE`, `OPTIONS` (the bundle's transport; every method needs a token, `OPTIONS` included: an `OPTIONS` request without `Authorization`, such as a CORS preflight, gets `401`) |

Required request headers: `Content-Type: application/json`,
`Accept: application/json, text/event-stream`, and the `Authorization` header below.

## Authentication

Every request acts on behalf of **one developer**, identified by their **personal MCP token**.

- The token is shown read-only in the account settings (`GET /api/me/settings`, field
  `mcpToken`). It is generated when the account is created and cannot be revoked by the developer.
- Send it on every request as a Bearer token:

  ```
  Authorization: Bearer <your-mcp-token>
  ```

- The token is never accepted in the URL or the body.
- The firewall (`mcp` in `config/packages/security.yaml`, authenticator
  `App\Security\McpTokenAuthenticator`) resolves the token with `App\Service\Developer\McpTokenManager`.
  The request is then associated with that developer. The identity cannot be changed through MCP.
- The endpoint is stateless: no PHP session and no session cookie.

Refusals (no tool runs):

| Case | Status | Body |
| --- | --- | --- |
| No `Authorization` header, or not a `Bearer` scheme | 401 | `{"error": "Authentication required."}` |
| Unknown token, empty token, or a token replaced by a newer one | 401 | `{"error": "Invalid MCP token."}` |
| Token of a deactivated developer | 401 | `{"error": "Invalid MCP token."}` |

Deactivating an account cuts its MCP access immediately. Reactivating it restores access with the
same token (API sessions opened before the deactivation are not restored).

## Deployment on the internal network

- The endpoint is served by the same application as the web interface. Put it behind the internal
  reverse proxy with TLS: the token is a bearer credential.
- **DNS rebinding protection**: the server only answers the host names listed in `MCP_ALLOWED_HOSTS`
  (comma-separated, no port). The default is `localhost`. Add the internal name agents use:

  ```
  MCP_ALLOWED_HOSTS=localhost,kanbai.internal
  ```

  Set it in `.env.local` or as a real environment variable, not in the committed `.env`.
- `MCP_TOKEN_ENCRYPTION_KEY` must be set to a production secret (see `docs/deployment.md`). Tokens
  are stored as SHA-256 hashes plus an encrypted copy; changing this key makes the copies unreadable.
- Tokens and their encrypted copies are never logged.

## Connecting an agent

Example configuration for an MCP client that supports HTTP servers with headers:

```json
{
  "mcpServers": {
    "kanbai": {
      "type": "http",
      "url": "https://kanbai.internal/mcp",
      "headers": {
        "Authorization": "Bearer <your-mcp-token>"
      }
    }
  }
}
```

Quick check with curl (should return the server information, with a `serverInfo` named `kanbai`):

```bash
curl -i -X POST https://kanbai.internal/mcp \
  -H "Authorization: Bearer <your-mcp-token>" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1.0.0"}}}'
```

## Tools

Every tool is a thin adapter over the application services in `src/Service`, the same services the
web API uses, so the business rules and their refusals are identical in both interfaces. Tools live in
`App\Mcp\`, the only namespace exposed by the registry (`config/packages/mcp.yaml`).

### `prepare_task_creation`

Returns everything needed to prepare a task creation in a single call. No argument. Acts on behalf of
the developer of the token.

```json
{
  "projects": [{"id": 1, "name": "Alpha", "url": null, "archived": false}],
  "teams": [{"id": 3, "name": "Core", "archived": false, "taskTypes": [{"id": 7, "name": "Bug"}]}]
}
```

- `projects`: all active (non-archived) projects, ordered by name; not filtered by team.
- `teams`: only the non-archived teams the developer is a member of, ordered by name.
- `taskTypes`: the types associated with the team, soft-deleted ones excluded, ordered by name (empty
  list when none). The per-type rules are not part of this response.

### `get_task`

Returns one task by its ID. Argument: `id` (integer, required; a missing or non-integer value is
refused by the protocol as a JSON-RPC error).

The result (`structuredContent`) is the task detail of the API (`GET /api/tasks/{id}`) adapted to an
agent (TASK 179): task data, rich-text description and DoD, `approvals`, `assignees`, `comments`
(with their attachments), `blockages` (full history) and direct `attachments`, except that:

- `project` is the full project `{"id", "name", "url", "archived"}`;
- there is no `actions` key (those are interface actions the MCP does not offer);
- `inActiveSprint` (boolean) tells whether the task takes part in an active sprint;
- `availableTools` lists, in this order, the tools among `start_task` and `finish_task` that would
  succeed for the developer of the token right now: `start_task` for a To do, unblocked task of an
  active sprint, unassigned or assigned to the developer, of a team the developer is a member of;
  `finish_task` for an In progress, unblocked task of an active sprint assigned to the developer;
- attachments (direct and of comments) have no `url`: their `id` is the argument of `get_attachment`.

- Any task can be read, whatever the teams of the developer. A task of an archived project is
  returned (with `"archived": true` on the project).
- An unknown, physically deleted or archived task gives a tool error (`isError: true`) with the text
  `Task not found.`
- Attachment content is read with `get_attachment`, given the attachment `id`.

### `get_attachment`

Returns one attachment by its ID (the `id` of the attachments listed by `get_task`). Argument: `id` (integer, required). The result
(`structuredContent`) is the attachment JSON of the API (`id`, `originalName`, `mimeType`, `size`,
`context`, `uploadedBy`, `createdAt`, `url`) plus `data`, the file content in base64.

- Same access rules as `get_task`: every context (task, description, DoD, comment), any task that is
  not archived, whatever the teams of the developer. Reading changes nothing.
- An unknown attachment, one of an archived task, or one whose stored file cannot be read gives the tool
  error `Attachment not found.`
- Logic: `App\Service\Attachment\McpAttachmentRetrieval`.

### `list_available_tasks`

Lists the tasks an agent can pick up. No argument. Acts on behalf of the developer of the token and
changes nothing. The result (`structuredContent`) is `{"tasks": [task, ...]}`, each task having the
same JSON as the tasks of the API lists (`id`, `title`, `project`, `team`, `type`, `storyPoints`,
`status`, `backlogPosition`, `blocked`, `readyForWork`, `approvalCount`, `requiredApprovals`, ...).
`approvalCount` is the number of distinct developers who approved, the creator excluded (same rule as
`readyForWork`, approvals of deactivated accounts included); `approvals` of `get_task` excludes the creator too.

- A task is listed only when it is To do, has no assignee, is not blocked, is not archived, and is
  planned in the active (not closed) sprint of its team.
- Every team the developer is a member of is considered, archived or not: an archived team keeps its
  active sprint until it is closed (TASK 184), and its To do unassigned tasks are listed and can be started
  with `start_task`, like those of any team. The list is team-scoped, so teammates get the same tasks.
- Ordered by `backlogPosition` ascending, then `id` ascending. `{"tasks": []}` when nothing matches.


### `create_task`

Creates a task in the backlog on behalf of the developer of the token (the creator). Arguments
(camelCase): `title` (string, required, trimmed, 1..255), `teamId`, `typeId`, `projectId` (integers,
required), `dod` (TipTap JSON document, required, with some non-blank text), `description` (TipTap
JSON document or `null`, optional). The result (`structuredContent`) is the task JSON of
`POST /api/tasks` (with its `id`).

- `storyPoints`, `assignees`, `projectName` and any other unknown argument are refused (JSON-RPC
  invalid-params error: the input schema has `additionalProperties: false`); nothing is created.
- The task is To do, unassigned, without story points, first in the backlog of the team; the
  approvals follow the rule of the type/team couple.
- The team must be an active team the developer is a member of; the type must be associated with
  it; the project is given by ID only and must be active. Refusals are tool errors (`isError: true`).
  An unknown team and a team the developer is not a member of give the same message
  (`Team <id> is not one of your teams.`), so an ID never reveals whether a team exists; the membership
  is checked under the team lock, against the members reloaded from the database (a developer removed
  from the team meanwhile is refused).
- Files (scope decision of TASK 105: parity with the interface): optional `files`, a list of
  `{"name", "data": base64}`. An `image` or `attachment` node of `description` or `dod` references a file by
  its 0-based index with `attrs.fileIndex`; it is rewritten as `attachmentId` (other attributes kept) and the
  final documents are validated like in the interface. A file referenced by the description gets the context
  `description`, by the DoD the context `dod`, a file referenced nowhere is a direct attachment of the task
  (context `task`). A file referenced by both documents is sent once and stored once per context: two
  attachments (contexts `description` and `dod`, two stored copies), each document rewritten with the
  `attachmentId` of its own context, like the same file inserted in both editors of the interface. An
  index out of range, invalid base64 or an `attachmentId` reference are refused; nothing is kept (no task, row or stored file). The DoD still needs
  some non-blank text (an image alone is refused; Unicode white space such as U+00A0 and zero-width
  characters such as U+200B count as blank) and cannot be changed afterwards (TASK 068).
- No anonymization confirmation is asked.
- Logic: `App\Service\Task\McpTaskCreation` over `TaskCreation` (rules shared with the API).

### `start_task`

Moves a task from To do to In progress on behalf of the developer of the token. Argument: `id`
(integer, required; a missing or non-integer `id` is refused by the input schema). The result
(`structuredContent`) is the task JSON of `POST /api/tasks` with the new `status` (`in_progress`)
and the updated `assignees`.

- Only a To do task moves; In progress and Done tasks are refused.
- An unassigned task gets the developer of the token as assignee (`TaskAssignments`). A task already
  assigned to the developer keeps its assignees unchanged; a task assigned to other developers only is
  refused (MCP rule: the web interface lets any developer move any task).
- A blocked task is refused and stays blocked.
- The developer must be a member of the team of the task (TASK 179, consistent with
  `list_available_tasks`): otherwise the tool error is the one of `create_task`,
  `Team <id> is not one of your teams.` Membership is checked under the team lock; this refusal comes
  after the other ones (blocked, not To do, assigned to others, outside an active sprint).
- The task must take part in an active sprint of its team (product decision of TASK 119, Kanbai.md §15):
  a task in the backlog only, or only in closed sprints, is refused, like in the interface (the API answers
  409 `status_transition_outside_active_sprint`).
- An unknown or archived task gives the tool error `Task not found.`; other refusals are tool errors
  (`isError: true`) and change nothing.
- Logic: `App\Service\Task\McpTaskStart` over `TaskStatusTransition` (transition rules shared with the API).

### `finish_task`

Moves a task from In progress to Done on behalf of the developer of the token. Argument: `id`
(integer, required). The result (`structuredContent`) is the task JSON with `status` `done`; the
assignees are unchanged.

- Only an In progress task moves; To do and Done tasks are refused (no Done -> Done).
- The developer of the token must be among the assignees (others may remain). An unassigned task or one
  assigned only to others is refused; there is no auto-assignment. The check runs under the transition locks.
- A blocked task is refused and stays blocked. No approval rule applies to Done.
- The task must take part in an active sprint of its team (product decision of TASK 119, Kanbai.md §15):
  an In progress task in the backlog only, or only in closed sprints, is refused, like in the interface (the
  API answers 409 `status_transition_outside_active_sprint`).
- An unknown or archived task gives the tool error `Task not found.`; other refusals are tool errors
  (`isError: true`) and change nothing.
- Logic: `App\Service\Task\McpTaskFinish` over `TaskStatusTransition` (transition rules shared with the API).

### `add_comment`

Adds a comment to a task on behalf of the developer of the token. Arguments: `id` (integer, required),
`content` (TipTap JSON document, required, with some non-blank text or an `image`/`attachment` node) and `files` (optional list of
`{"name": string, "data": base64}`). The result (`structuredContent`) is the comment JSON of the API
(`id`, `author`, `content`, `attachments`, `sprintOccurrence`, `createdAt`, `updatedAt`).

- Any non-archived task can be commented by ID: no assignment, no team rule. The comment never changes
  the assignees, the status, the blockage or the approvals (even on a Ready for work task).
- Same rich text rules as the interface. Each file of `files` becomes an attachment of the comment (context
  `comment`), in order, with no anonymization confirmation. An `image` or `attachment` node of `content`
  references a file by its 0-based index with `attrs.fileIndex` (rewritten as `attachmentId`, other attributes
  kept); an image alone is a valid comment; unreferenced files stay listed with the comment.
- Invalid or empty content, invalid base64, unknown or extra arguments (`author`, `anonymized`, ...) are
  refused and nothing is stored (comment and files are written in one transaction).
- An unknown or archived task gives the tool error `Task not found.`
- Logic: `App\Service\Comment\McpCommentAddition` over `Comments::addWithFiles()`.

## Errors

Three kinds of errors reach the agent, and they are never mixed:

- **Tool errors** (`isError: true` in the tool result): a business refusal (for example a task
  that is not To do, a blocked task, a task outside an active sprint, a developer who is not an assignee) or an unknown/archived task
  (`Task not found.`). The text is the reason; nothing has been changed. An unexpected failure inside
  a tool (storage I/O error, database error...) is also a tool error, with the generic text
  `Internal error, the operation was not applied.`: nothing has been applied, and the detail is
  logged on the server, never the arguments nor the token: the log carries the tool, the developer id,
  and for the exception and each chained one its class, its code and its trace without arguments.
  The messages of database exceptions (DBAL, PDO) are not logged, since PostgreSQL repeats the offending
  values in them; only their SQLSTATE is.
- A developer deactivated after the authentication of the request but before the write is refused by
  `create_task`, `add_comment` and `finish_task` (tool error `Developer <id> is deactivated.`, nothing
  written): the state of the developer is read again from the database under the locks of the write.
- **JSON-RPC errors** (protocol level): a call to an unknown tool, a missing or non-integer
  argument, an unknown argument (`additionalProperties: false`), or a malformed request. Nothing runs.
- **HTTP errors** before the protocol: `401` with the bodies listed in [Authentication](#authentication).

## Conventions

The same rules as the JSON API apply (see [docs/api.md](api.md)):

- IDs are integers, generated by the database. Tools take IDs, never names (`create_task` takes
  `projectId`, `teamId`, `typeId`).
- Dates are UTC, serialized as ISO 8601 with an offset.
- Rich text (`dod`, `description`, `content`) is a TipTap/ProseMirror JSON document, never HTML, validated by
  `App\Service\RichText\RichTextValidator`; `null` is an empty document where the argument allows it.

Tools are listed by the registry: a client can discover their input schemas with the MCP `tools/list`
method.
