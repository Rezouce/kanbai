import { TEAM_KEY_PATTERN, TYPE_KEY_PATTERN } from '../config/repo-rules.js';
import { formatStoryPoints, parseStoryPoints } from './story-points.js';
import { PRIORITIES, type Priority, type StoryPoints } from './types.js';

export const TYPE_LABEL_PREFIX = 'type:';
export const TEAM_LABEL_PREFIX = 'team:';
export const STORY_POINTS_LABEL_PREFIX = 'sp:';

export const IN_PROGRESS_LABEL = 'status:in-progress';
export const READY_LABEL = 'ready';
export const BLOCKED_LABEL = 'blocked';
export const ABANDONED_LABEL = 'abandoned';
/** Time tracking paused on an In progress task. */
export const PAUSED_LABEL = 'paused';
/**
 * The task is queued for the next sprint of the team without team: `next-sprint`. With a team,
 * `next-sprint:<team>` (`nextSprintLabel`).
 */
export const NEXT_SPRINT_LABEL = 'next-sprint';

/** Label of each priority. */
export const PRIORITY_LABELS: Readonly<Record<Priority, string>> = {
  critical: 'priority:critical',
  high: 'priority:high',
  normal: 'priority:normal',
  low: 'priority:low',
};

/** Label colors, written `#rrggbb`. */
export const LABEL_COLORS = {
  type: '#1d76db',
  team: '#006b75',
  priority: {
    critical: '#b60205',
    high: '#d93f0b',
    normal: '#fbca04',
    low: '#c2e0c6',
  } satisfies Record<Priority, string>,
  storyPoints: '#5319e7',
  inProgress: '#0e8a16',
  ready: '#2ea44f',
  blocked: '#e11d21',
  abandoned: '#6a737d',
  paused: '#bfd4f2',
  nextSprint: '#c5def5',
} as const;

/** Label of a task type. Throws a `RangeError` when `key` is not lowercase kebab-case. */
export function typeLabel(key: string): string {
  if (!TYPE_KEY_PATTERN.test(key)) {
    throw new RangeError(`Invalid type key "${key}": expected lowercase kebab-case.`);
  }
  return `${TYPE_LABEL_PREFIX}${key}`;
}

/**
 * Type key of a `type:*` label, null for any other label. The key is returned as written, even
 * when it is not a valid type key, so that the task model reports it as an unknown type.
 */
export function parseTypeLabel(name: string): string | null {
  if (!name.startsWith(TYPE_LABEL_PREFIX)) return null;
  const key = name.slice(TYPE_LABEL_PREFIX.length);
  return key === '' ? null : key;
}

/** Label of a team. Throws a `RangeError` when `key` is not lowercase kebab-case. */
export function teamLabel(key: string): string {
  if (!TEAM_KEY_PATTERN.test(key)) {
    throw new RangeError(`Invalid team key "${key}": expected lowercase kebab-case.`);
  }
  return `${TEAM_LABEL_PREFIX}${key}`;
}

/** Team key of a `team:*` label as written, null for any other label (see `parseTypeLabel`). */
export function parseTeamLabel(name: string): string | null {
  if (!name.startsWith(TEAM_LABEL_PREFIX)) return null;
  const key = name.slice(TEAM_LABEL_PREFIX.length);
  return key === '' ? null : key;
}

/** Label of a priority. */
export function priorityLabel(priority: Priority): string {
  return PRIORITY_LABELS[priority];
}

/** Priority of a `priority:*` label. Null for any other label, including an unknown priority. */
export function parsePriorityLabel(name: string): Priority | null {
  return PRIORITIES.find((priority) => PRIORITY_LABELS[priority] === name) ?? null;
}

/** Label of a story points estimate, in the canonical format. Throws like `formatStoryPoints`. */
export function storyPointsLabel(value: StoryPoints): string {
  return `${STORY_POINTS_LABEL_PREFIX}${formatStoryPoints(value)}`;
}

/** Whether `name` is a `sp:*` label, valid or not. */
export function isStoryPointsLabel(name: string): boolean {
  return name.startsWith(STORY_POINTS_LABEL_PREFIX);
}

/**
 * Story points of a `sp:*` label written in the canonical format. Null for any other label and
 * for an invalid `sp:*` label (`sp:03`, `sp:1.50`, `sp:-1`); `isStoryPointsLabel` tells them apart.
 */
export function parseStoryPointsLabel(name: string): StoryPoints | null {
  if (!isStoryPointsLabel(name)) return null;
  return parseStoryPoints(name.slice(STORY_POINTS_LABEL_PREFIX.length));
}

/**
 * Label of a task queued for the next sprint of `team`: `next-sprint`, or `next-sprint:<team>`
 * for a team. Throws a `RangeError` when `team` is not lowercase kebab-case.
 */
export function nextSprintLabel(team: string | null): string {
  if (team === null) return NEXT_SPRINT_LABEL;
  if (!TEAM_KEY_PATTERN.test(team)) {
    throw new RangeError(`Invalid team key "${team}": expected lowercase kebab-case.`);
  }
  return `${NEXT_SPRINT_LABEL}:${team}`;
}

/**
 * Team of a next sprint label: null for `next-sprint`, the key for `next-sprint:<team>`, undefined
 * for any other label (including `next-sprint:` with an invalid team key).
 */
export function parseNextSprintLabel(name: string): string | null | undefined {
  if (name === NEXT_SPRINT_LABEL) return null;
  const prefix = `${NEXT_SPRINT_LABEL}:`;
  if (!name.startsWith(prefix)) return undefined;
  const key = name.slice(prefix.length);
  return TEAM_KEY_PATTERN.test(key) ? key : undefined;
}
