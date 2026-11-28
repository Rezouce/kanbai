import { parseIssueBody } from './issue-body.js';
import {
  ABANDONED_LABEL,
  BLOCKED_LABEL,
  IN_PROGRESS_LABEL,
  isStoryPointsLabel,
  parsePriorityLabel,
  parseStoryPointsLabel,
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

/** Codes of the anomalies that flag a task as "needs attention". */
export type AnomalyCode =
  | 'missing-type'
  | 'multiple-types'
  | 'unknown-type'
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
  /** Key of the single `type:*` label, kept even when the type is unknown. Null when there is none or several. */
  readonly type: string | null;
  /** Priority of the `priority:*` label: `normal` when missing, the most urgent one when several. */
  readonly priority: Priority;
  /** Story points of the single `sp:*` label. Null when there is none, several, or it is invalid. */
  readonly estimate: StoryPoints | null;
  /** First assignee, null when there is none. */
  readonly assignee: ForgeUser | null;
  readonly milestone: string | null;
  readonly anomalies: readonly Anomaly[];
}

/** Status of an issue: closed + `abandoned` → abandoned, closed → done, open + `status:in-progress` → in-progress, open → todo. */
export function deriveStatus(snapshot: Pick<IssueSnapshot, 'state' | 'labels'>): Status {
  if (snapshot.state === 'closed') {
    return snapshot.labels.includes(ABANDONED_LABEL) ? 'abandoned' : 'done';
  }
  return snapshot.labels.includes(IN_PROGRESS_LABEL) ? 'in-progress' : 'todo';
}

const quoted = (labels: readonly string[]): string =>
  labels.map((label) => `"${label}"`).join(', ');

/**
 * Derives the task facts of an issue. `knownTypes` are the type keys of the repository's
 * `.kanbai.yaml`. Never throws: whatever the forge returns is shown, with anomalies.
 */
export function deriveTask(snapshot: IssueSnapshot, knownTypes: readonly string[]): TaskFacts {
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

  return {
    status: deriveStatus(snapshot),
    blocked: labels.includes(BLOCKED_LABEL),
    type,
    priority,
    estimate,
    assignee: firstAssignee ?? null,
    milestone: snapshot.milestone,
    anomalies,
  };
}
