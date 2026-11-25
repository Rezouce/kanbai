# Mcp

MCP server for AI agents (`symfony/mcp-bundle`, endpoint `POST /mcp`, see `docs/mcp.md`).
Authentication is done by the firewall (`App\Security\McpTokenAuthenticator`, personal MCP
token); the tools in this folder carry no authentication logic of their own.

MCP tools are thin adapters: they map input to the same application services
(`src/Service`) used by the JSON API, and never access Doctrine repositories or tables
directly. See `docs/architecture.md`. 
Tools:

- `prepare_task_creation` (`TaskCreationPreparationTool`, TASK 061): no argument; returns the
  active projects and the developer's non-archived teams with their task types
  (`App\Service\Task\TaskCreationPreparation`).
- `get_task` (`TaskRetrievalTool`, TASK 062): argument `id`; returns the task detail (comments,
  blockages, approvals, assignees, attachments, DoD) with the full project, without `actions`, with
  `inActiveSprint` and `availableTools` (`start_task` / `finish_task` that would succeed for the
  developer), and attachments without `url` (their `id` is the argument of `get_attachment`)
  (`App\Service\Task\TaskRetrieval`, TASK 179). Unknown or archived task: tool error `Task not found.`
- `list_available_tasks` (`AvailableTaskListTool`, TASK 063): no argument; returns `{"tasks": [...]}`,
  the To do, unassigned, unblocked, non-archived tasks in the active sprint of the developer's
  teams, archived or not (TASK 200; an archived team keeps its active sprint, TASK 184)
  (`App\Service\Task\AvailableTaskList`). Read-only.
- `create_task` (`TaskCreationTool`, TASK 064): arguments `title`, `teamId`, `typeId`, `projectId`,
  `dod` (required, non-empty TipTap document), `description` (optional) and `files` (optional list of
  `{"name", "data": base64}`, referenced by `attrs.fileIndex` in `description` or `dod`; a file referenced by
  both is stored once per document, as two attachments); creates a To do task at the top of the team
  backlog and returns it (`App\Service\Task\McpTaskCreation` over `TaskCreation`).
  `storyPoints`, `assignees`, `projectName` and unknown arguments are refused
  (`additionalProperties: false`). An unknown team and a team the developer is not a member of give the
  same tool error `Team <id> is not one of your teams.` (membership checked under the team lock); a DoD
  of Unicode white space or zero-width characters only is empty. Any unexpected failure of a tool is the
  tool error "Internal error, the operation was not applied." (nothing applied, detail logged).
- `start_task` (`TaskStartTool`, TASK 065): argument `id` (required integer); moves a To do task to
  In progress and returns the task JSON (status and assignees updated). Unassigned task: the developer
  of the token becomes its assignee; task assigned to others only, blocked, not To do, or not in an active
  sprint of its team (TASK 119, backlog or closed sprints only), or of a team the developer is not a member
  of (TASK 179, same message as `create_task`: `Team <id> is not one of your teams.`): tool error.
  Unknown or archived task: `Task not found.` (`App\Service\Task\McpTaskStart` over `TaskStatusTransition`).
- `finish_task` (`TaskFinishTool`, TASK 066): argument `id` (required integer); moves an In progress
  task to Done and returns the task JSON. The developer of the token must be among the assignees
  (no auto-assignment); unassigned task, assigned to others only, blocked, not In progress, or not in an
  active sprint of its team (TASK 119, backlog or closed sprints only): tool error.
  Unknown or archived task: `Task not found.` (`App\Service\Task\McpTaskFinish` over `TaskStatusTransition`).
- `add_comment` (`CommentAdditionTool`, TASK 067): arguments `id` (required integer), `content` (required
  TipTap document with some non-blank text or an image/attachment node) and optional `files` (list of
  `{"name", "data": base64}`, each stored as an attachment of the comment, in order, no anonymization flag);
  an image/attachment node of `content` references a file by its 0-based index with `attrs.fileIndex`
  (rewritten as `attachmentId`).
  Returns the comment JSON (author = developer of the token). No assignment required; assignees, status,
  blockage and approvals unchanged. Unknown or archived task: `Task not found.`; invalid content or base64:
  tool error, nothing stored (`App\Service\Comment\McpCommentAddition` over `Comments::addWithFiles()`).
- `get_attachment` (`AttachmentRetrievalTool`, TASK 105): argument `id` (required integer); returns the
  attachment JSON (`id`, `originalName`, `mimeType`, `size`, `context`, `uploadedBy`, `createdAt`, `url`) plus
  `data`, the file content in base64. Same access rules as `get_task`, read-only. Unknown attachment, or one
  of an archived task, or whose stored file cannot be read: tool error `Attachment not found.` (`App\Service\Attachment\McpAttachmentRetrieval`).
