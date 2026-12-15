import { parseIssueBody } from './issue-body.js';
import { isNativeInProgress } from './native-status.js';
import {
  ABANDONED_LABEL,
  BLOCKED_LABEL,
  IN_PROGRESS_LABEL,
  isStoryPointsLabel,
  PAUSED_LABEL,
  parsePriorityLabel,
  parseStoryPointsLabel,
  parseNextSprintLabel,
  parseTeamLabel,
  parseTypeLabel,
  priorityLabel,
} from './labels.js';
import {
  DEFAULT_PRIORITY,
  PRIORITIES,
  type ForgeUser,
  type IssueSnapshot,
  type Priority,
  type Status,
  type StoryPoints,
} from './types.js';

/** Whether two forge logins name the same user: logins are case-insensitive on GitHub and GitLab. */
export function sameLogin(a: string, b: string): boolean {
  return a.toLowerCase() === b.toLowerCase();
}

/** Codes of the anomalies that flag a task as "needs attention". */
export type AnomalyCode =
  | 'missing-type'
  | 'multiple-types'
  | 'unknown-type'
  | 'missing-team'
  | 'multiple-teams'
  | 'unknown-team'
  | 'multiple-priorities'
  | 'multiple-story-points'
  | 'invalid-story-points'
  | 'multiple-assignees'
  | 'missing-dod';

export interface Anomaly {
  readonly code: AnomalyCode;
  /** English explanation, shown in the UI and the CLI. */
  readonly message: string;
}

/** What KanbAI derives from an issue snapshot. */
export interface TaskFacts {
  readonly status: Status;
  readonly blocked: boolean;
  /**
   * In progress with time tracking paused (`paused`). Always false in any other status: the
   * label means nothing there.
   */
  readonly paused: boolean;
  /** Key of the single `type:*` label, kept even when the type is unknown. Null when there is none or several. */
  readonly type: string | null;
  /**
   * Key of the single `team:*` label, kept even when the team is unknown. Null when there is none
   * or several, and always in a repository that declares no team.
   */
  readonly team: string | null;
  /** Priority of the `priority:*` label: `normal` when missing, the most urgent one when several. */
  readonly priority: Priority;
  /** Story points of the single `sp:*` label. Null when there is none, several, or it is invalid. */
  readonly estimate: StoryPoints | null;
  /** First assignee, null when there is none. */
  readonly assignee: ForgeUser | null;
  readonly milestone: string | null;
  /**
   * Teams whose next sprint the task is queued for, from its `next-sprint` labels: null for
   * `next-sprint` (the sprints without team), the key for `next-sprint:<team>`.
   */
  readonly nextSprintTeams: readonly (string | null)[];
  readonly anomalies: readonly Anomaly[];
}

/**
 * Status of an issue: closed + `abandoned` or a native status in the Canceled category →
 * abandoned, closed → done, open + `status:in-progress` or a native status in the In progress
 * category → in-progress, open → todo. The label still counts where the native status is used, so
 * that a task started before the repository had native statuses stays In progress until KanbAI
 * moves it to the native status.
 */
export function deriveStatus(snapshot: Pick<IssueSnapshot, 'state' | 'labels' | 'status'>): Status {
  if (snapshot.state === 'closed') {
    return snapshot.labels.includes(ABANDONED_LABEL) || snapshot.status?.category === 'canceled'
      ? 'abandoned'
      : 'done';
  }
  return snapshot.labels.includes(IN_PROGRESS_LABEL) || isNativeInProgress(snapshot.status)
    ? 'in-progress'
    : 'todo';
}

const quoted = (labels: readonly string[]): string =>
  labels.map((label) => `"${label}"`).join(', ');

/**
 * Derives the task facts of an issue. `knownTypes` are the type keys of the repository's
 * `.kanbai.yaml`, `knownTeams` its team keys, null when it declares no team (team labels are then
 * ignored). Never throws: whatever the forge returns is shown, with anomalies.
 */
export function deriveTask(
  snapshot: IssueSnapshot,
  knownTypes: readonly string[],
  knownTeams: readonly string[] | null = null,
): TaskFacts {
  const labels = [...new Set(snapshot.labels)];
  const anomalies: Anomaly[] = [];

  const typeLabels = labels.filter((label) => parseTypeLabel(label) !== null);
  const typeKeys = typeLabels.flatMap((label) => parseTypeLabel(label) ?? []);
  if (typeKeys.length === 0) {
    anomalies.push({ code: 'missing-type', message: 'The issue has no type:* label.' });
  } else if (typeKeys.length > 1) {
    anomalies.push({
      code: 'multiple-types',
      message: `The issue has several type labels: ${quoted(typeLabels)}.`,
    });
  }
  for (const key of typeKeys) {
    if (!knownTypes.includes(key)) {
      anomalies.push({
        code: 'unknown-type',
        message: `The type "${key}" is not defined in .kanbai.yaml.`,
      });
    }
  }
  const type = typeKeys.length === 1 ? (typeKeys[0] ?? null) : null;

  let team: string | null = null;
  if (knownTeams !== null) {
    const teamLabels = labels.filter((label) => parseTeamLabel(label) !== null);
    const teamKeys = teamLabels.flatMap((label) => parseTeamLabel(label) ?? []);
    if (teamKeys.length === 0) {
      anomalies.push({ code: 'missing-team', message: 'The issue has no team:* label.' });
    } else if (teamKeys.length > 1) {
      anomalies.push({
        code: 'multiple-teams',
        message: `The issue has several team labels: ${quoted(teamLabels)}.`,
      });
    }
    for (const key of teamKeys) {
      if (!knownTeams.includes(key)) {
        anomalies.push({
          code: 'unknown-team',
          message: `The team "${key}" is not declared in .kanbai.yaml.`,
        });
      }
    }
    team = teamKeys.length === 1 ? (teamKeys[0] ?? null) : null;
  }

  const priorities = PRIORITIES.filter((priority) =>
    labels.some((label) => parsePriorityLabel(label) === priority),
  );
  if (priorities.length > 1) {
    anomalies.push({
      code: 'multiple-priorities',
      message: `The issue has several priority labels: ${quoted(priorities.map(priorityLabel))}.`,
    });
  }
  const priority = priorities[0] ?? DEFAULT_PRIORITY;

  const storyPointsLabels = labels.filter(isStoryPointsLabel);
  if (storyPointsLabels.length > 1) {
    anomalies.push({
      code: 'multiple-story-points',
      message: `The issue has several story points labels: ${quoted(storyPointsLabels)}.`,
    });
  }
  const invalidStoryPoints = storyPointsLabels.filter(
    (label) => parseStoryPointsLabel(label) === null,
  );
  if (invalidStoryPoints.length > 0) {
    anomalies.push({
      code: 'invalid-story-points',
      message: `Invalid story points labels: ${quoted(invalidStoryPoints)}. Write them in the canonical format, such as "sp:0.5" or "sp:3".`,
    });
  }
  const [firstStoryPoints] = storyPointsLabels;
  const estimate =
    storyPointsLabels.length === 1 && firstStoryPoints !== undefined
      ? parseStoryPointsLabel(firstStoryPoints)
      : null;

  const [firstAssignee] = snapshot.assignees;
  if (snapshot.assignees.length > 1 && firstAssignee !== undefined) {
    anomalies.push({
      code: 'multiple-assignees',
      message: `The issue has ${String(snapshot.assignees.length)} assignees. KanbAI uses the first one, ${firstAssignee.login}.`,
    });
  }

  if (parseIssueBody(snapshot.body).definitionOfDone === null) {
    anomalies.push({
      code: 'missing-dod',
      message: 'The issue body has no "## Definition of Done" section.',
    });
  }

  const status = deriveStatus(snapshot);
  return {
    status,
    blocked: labels.includes(BLOCKED_LABEL),
    paused: status === 'in-progress' && labels.includes(PAUSED_LABEL),
    type,
    team,
    priority,
    estimate,
    assignee: firstAssignee ?? null,
    milestone: snapshot.milestone,
    nextSprintTeams: labels.flatMap((label) => {
      const team = parseNextSprintLabel(label);
      return team === undefined ? [] : [team];
    }),
    anomalies,
  };
}

/**
 * Whether a task belongs to another team than the user's, which hides it from the user's backlog
 * and keeps it out of their sprints: the user has a team, the repository declares teams, and the
 * single team label of the task names another team the repository declares. A task without team,
 * with several or with an unknown one is never another team's: KanbAI cannot attribute it.
 */
export function isOtherTeam(
  taskTeam: string | null,
  repoTeams: readonly string[] | null,
  userTeam: string | null,
): boolean {
  return (
    userTeam !== null &&
    repoTeams !== null &&
    taskTeam !== null &&
    taskTeam !== userTeam &&
    repoTeams.includes(taskTeam)
  );
}
