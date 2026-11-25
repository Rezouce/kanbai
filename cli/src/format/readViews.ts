/**
 * Text rendering of the read commands (TASK 203): `tasks available`, `task prepare`, `task get`,
 * `attachment get`. Pure functions from the tool results (structuredContent, shapes documented in
 * docs/mcp.md) to lines of text, in English like the rest of the CLI; `--json` bypasses them.
 */
import { formatTable } from '../output.js';
import type { TipTapDoc } from '../richtext/index.js';

/** `{"id", "name"}` of a project, team or type (ReferenceView). */
export interface Reference {
  id: number;
  name: string;
}

/** `{"id", "name", "avatar"}` of a developer (DeveloperSummaryView). */
export interface DeveloperSummary {
  id: number;
  name: string;
  avatar?: string | null;
}

/** Task JSON of the lists (TaskView), as returned by `list_available_tasks`. */
export interface TaskSummary {
  id: number;
  title: string;
  project: Reference;
  team: Reference;
  type: Reference;
  storyPoints: number | null;
  status: string;
  blocked: boolean;
}

/** Attachment JSON (AttachmentView); `url` is absent from `get_task`, `data` only in `get_attachment`. */
export interface AttachmentMeta {
  id: number;
  originalName: string;
  mimeType: string;
  size: number;
  context: string;
  uploadedBy?: DeveloperSummary | null;
  createdAt?: string;
  url?: string;
}

export interface CommentDetail {
  id: number;
  author: DeveloperSummary;
  content: TipTapDoc | null;
  attachments?: AttachmentMeta[];
  sprintOccurrence?: { id: number; sprint: { id: number; number: number; name: string } } | null;
  createdAt: string;
  updatedAt?: string;
}

export interface BlockageDetail {
  id: number;
  comment: string;
  blockedAt: string | null;
  blockedBy: DeveloperSummary | null;
  unblockedAt: string | null;
  unblockedBy: DeveloperSummary | null;
}

/** Result of `get_task` (TaskRetrieval): task detail with the full project, inActiveSprint, availableTools. */
export interface TaskDetail {
  id: number;
  title: string;
  description: TipTapDoc | null;
  dod: TipTapDoc | null;
  project: Reference & { url?: string | null; archived?: boolean };
  team: Reference;
  type: Reference;
  storyPoints: number | null;
  status: string;
  blocked: boolean;
  readyForWork?: boolean;
  approvalCount?: number;
  requiredApprovals?: number | null;
  creator?: DeveloperSummary | null;
  assignees?: DeveloperSummary[];
  createdAt?: string;
  approvals?: DeveloperSummary[];
  comments?: CommentDetail[];
  attachments?: AttachmentMeta[];
  blockages?: BlockageDetail[];
  inActiveSprint?: boolean;
  availableTools?: string[];
}

/** Result of `prepare_task_creation` (TaskCreationPreparationView). */
export interface TaskCreationPreparation {
  projects: Array<Reference & { url?: string | null; archived?: boolean }>;
  teams: Array<Reference & { archived?: boolean; taskTypes: Reference[] }>;
}

const STATUS_LABELS: Record<string, string> = { todo: 'To do', in_progress: 'In progress', done: 'Done' };

const CONTEXT_LABELS: Record<string, string> = {
  task: 'task',
  description: 'description',
  dod: 'DoD',
  comment: 'comment',
};

/** Commands equivalent to the MCP tools of `availableTools`. */
const TOOL_COMMANDS: Record<string, (taskId: number) => string> = {
  start_task: (taskId) => `kanbai task start ${taskId}`,
  finish_task: (taskId) => `kanbai task finish ${taskId}`,
};

/** Status label of the application (To do, In progress, Done); unknown values as is. */
export function statusLabel(status: string): string {
  return STATUS_LABELS[status] ?? status;
}

/** Story points, or `-` when not estimated. */
export function storyPointsLabel(storyPoints: number | null | undefined): string {
  return storyPoints === null || storyPoints === undefined ? '-' : String(storyPoints);
}

/** `2026-11-20T10:12:00+00:00` -> `2026-11-20 10:12 UTC`; unparsable values as is, null as `-`. */
export function dateLabel(iso: string | null | undefined): string {
  if (iso === null || iso === undefined || iso === '') {
    return '-';
  }
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return iso;
  }

  return `${date.toISOString().slice(0, 16).replace('T', ' ')} UTC`;
}

/** Human readable size: `512 B`, `1.5 KB`, `2.3 MB`, `1.1 GB`. */
export function sizeLabel(bytes: number): string {
  const units = ['B', 'KB', 'MB', 'GB'];
  let value = bytes;
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit++;
  }

  return unit === 0 ? `${value} ${units[0]}` : `${Number(value.toFixed(1))} ${units[unit]}`;
}

export function contextLabel(context: string): string {
  return CONTEXT_LABELS[context] ?? context;
}

function reference(ref: Reference): string {
  return `${ref.name} (#${ref.id})`;
}

function developers(list: readonly DeveloperSummary[] | undefined, none: string): string {
  return list === undefined || list.length === 0 ? none : list.map((developer) => developer.name).join(', ');
}

/** Lines of `kanbai tasks available`. */
export function renderAvailableTasks(tasks: readonly TaskSummary[]): string[] {
  if (tasks.length === 0) {
    return ['No task available (To do, unassigned, unblocked, in an active sprint of your teams).'];
  }

  return [
    ...formatTable(
      ['ID', 'Status', 'Team', 'Type', 'Project', 'SP', 'Title'],
      tasks.map((task) => [
        String(task.id),
        statusLabel(task.status),
        task.team.name,
        task.type.name,
        task.project.name,
        storyPointsLabel(task.storyPoints),
        task.title,
      ]),
    ),
    '',
    'Details: kanbai task get <id>   Start: kanbai task start <id>',
  ];
}

/** Lines of `kanbai task prepare`. */
export function renderTaskCreationPreparation(preparation: TaskCreationPreparation): string[] {
  const lines = ['Active projects (--project <id>):'];
  if (preparation.projects.length === 0) {
    lines.push('  (no active project)');
  }
  lines.push(...idLines(preparation.projects, '  '));

  lines.push('', 'Your teams (--team <id>) and their task types (--type <id>):');
  if (preparation.teams.length === 0) {
    lines.push('  (no team)');
  }
  for (const team of preparation.teams) {
    lines.push(`  ${team.id}  ${team.name}`);
    if (team.taskTypes.length === 0) {
      lines.push('      (no task type: no task can be created in this team)');
    }
    lines.push(...idLines(team.taskTypes, '      type '));
  }

  return lines;
}

/** `<prefix><id>  <name>` per item, IDs padded to the widest. */
function idLines(items: readonly Reference[], prefix: string): string[] {
  const width = Math.max(0, ...items.map((item) => String(item.id).length));

  return items.map((item) => `${prefix}${String(item.id).padEnd(width)}  ${item.name}`);
}

function indent(lines: readonly string[], prefix: string): string[] {
  return lines.map((line) => (line === '' ? line : `${prefix}${line}`));
}

/** Lines of `kanbai task get`; `toMarkdown` is docToMarkdown (injected so that tests can replace it). */
export function renderTaskDetail(task: TaskDetail, toMarkdown: (doc: TipTapDoc | null) => string): string[] {
  const project = `${reference(task.project)}${task.project.archived === true ? ' [archived]' : ''}`;
  const approvals =
    task.requiredApprovals === null || task.requiredApprovals === undefined
      ? `${task.approvalCount ?? 0}`
      : `${task.approvalCount ?? 0}/${task.requiredApprovals}`;
  const approvalNames = task.approvals !== undefined && task.approvals.length > 0 ? ` (${developers(task.approvals, '')})` : '';
  const ready = task.readyForWork === true ? ', ready for work' : '';

  const header: Array<[string, string]> = [
    ['Status', statusLabel(task.status)],
    ['Team', reference(task.team)],
    ['Type', reference(task.type)],
    ['Project', project],
    ['Story points', storyPointsLabel(task.storyPoints)],
    ['Assignees', developers(task.assignees, 'none')],
    ['Active sprint', task.inActiveSprint === true ? 'yes' : 'no'],
    ['Blocked', blockageLabel(task)],
    ['Approvals', `${approvals}${approvalNames}${ready}`],
  ];
  if (task.creator !== undefined && task.creator !== null) {
    header.push(['Created by', `${task.creator.name}, ${dateLabel(task.createdAt)}`]);
  }
  const width = Math.max(...header.map(([label]) => label.length)) + 3;

  const lines = [`Task #${task.id}: ${task.title}`];
  for (const [label, value] of header) {
    lines.push(`${`${label}:`.padEnd(width)}${value}`);
  }

  lines.push('', '## Description', '', markdownOrEmpty(task.description, toMarkdown));
  lines.push('', '## DoD', '', markdownOrEmpty(task.dod, toMarkdown));

  const comments = task.comments ?? [];
  lines.push('', `## Comments (${comments.length})`);
  for (const comment of comments) {
    const closing = comment.sprintOccurrence ? ` (closing of sprint ${comment.sprintOccurrence.sprint.name})` : '';
    lines.push('', `### ${comment.author.name}, ${dateLabel(comment.createdAt)}${closing} (#${comment.id})`, '');
    lines.push(markdownOrEmpty(comment.content, toMarkdown));
    const attachments = comment.attachments ?? [];
    if (attachments.length > 0) {
      lines.push('', 'Comment attachments:', ...indent(attachmentTable(attachments, false), '  '));
    }
  }

  const attachments = task.attachments ?? [];
  lines.push('', `## Attachments (${attachments.length})`);
  if (attachments.length > 0) {
    lines.push('', ...attachmentTable(attachments, true));
  }
  if (attachments.length > 0 || comments.some((comment) => (comment.attachments ?? []).length > 0)) {
    lines.push('', 'Download: kanbai attachment get <id> [-o <path|dir|->]');
  }

  lines.push('', '## Available actions', '');
  const tools = task.availableTools ?? [];
  if (tools.length === 0) {
    lines.push('None (you can neither start nor finish this task now).');
  }
  for (const tool of tools) {
    lines.push(TOOL_COMMANDS[tool]?.(task.id) ?? `MCP tool ${tool}`);
  }

  return lines;
}

function blockageLabel(task: TaskDetail): string {
  if (!task.blocked) {
    return 'no';
  }
  const current = [...(task.blockages ?? [])].reverse().find((blockage) => blockage.unblockedAt === null);
  if (current === undefined) {
    return 'yes';
  }
  const by = current.blockedBy !== null ? ` by ${current.blockedBy.name}` : '';
  const comment = current.comment.trim() === '' ? '' : `: ${current.comment.trim().replace(/\s*\n\s*/g, ' / ')}`;

  return `yes, since ${dateLabel(current.blockedAt)}${by}${comment}`;
}

function markdownOrEmpty(doc: TipTapDoc | null, toMarkdown: (doc: TipTapDoc | null) => string): string {
  const markdown = toMarkdown(doc).trim();

  return markdown === '' ? '(empty)' : markdown;
}

function attachmentTable(attachments: readonly AttachmentMeta[], withContext: boolean): string[] {
  const headers = withContext ? ['ID', 'Name', 'Type', 'Size', 'Context'] : ['ID', 'Name', 'Type', 'Size'];

  return formatTable(
    headers,
    attachments.map((attachment) => {
      const row = [String(attachment.id), attachment.originalName, attachment.mimeType, sizeLabel(attachment.size)];

      return withContext ? [...row, contextLabel(attachment.context)] : row;
    }),
  );
}

/** Lines of `kanbai attachment get` once the file is written (never the content). */
export function renderAttachmentWritten(attachment: AttachmentMeta, path: string): string[] {
  const lines = [
    `File written: ${path}`,
    `Attachment #${attachment.id}: ${attachment.originalName} (${attachment.mimeType}, ${sizeLabel(attachment.size)}), context ${contextLabel(attachment.context)}`,
  ];
  if (attachment.uploadedBy !== undefined && attachment.uploadedBy !== null) {
    lines.push(`Uploaded by ${attachment.uploadedBy.name}, ${dateLabel(attachment.createdAt)}`);
  }

  return lines;
}
