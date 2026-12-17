import type { BacklogItem } from './backlog.js';

/** What the sprint menu of a backlog task can do. */
export type SprintActionKey = 'add-active' | 'remove-active' | 'add-next' | 'remove-next';

/** One entry of the sprint menu of a backlog task, with its confirmation. */
export interface SprintAction {
  readonly key: SprintActionKey;
  /** Menu entry. */
  readonly label: string;
  /** Why the entry cannot be used, null when it can. */
  readonly disabledReason: string | null;
  /** Title of the confirmation. */
  readonly title: string;
  readonly consequences: readonly string[];
  readonly confirmLabel: string;
  /** Notice shown once done. */
  readonly done: string;
}

type SprintItem = Pick<
  BacklogItem,
  'ref' | 'milestone' | 'otherSprint' | 'missingStoryPoints' | 'nextSprint'
>;

/** Whether the task sits in the active sprint, named `activeSprintName` (null when none is active). */
export function inActiveSprint(
  item: Pick<BacklogItem, 'milestone'>,
  activeSprintName: string | null,
): boolean {
  return activeSprintName !== null && item.milestone === activeSprintName;
}

/**
 * The tasks that are not in the active sprint, named `activeSprintName`, and how many were left
 * out. Every task when no sprint is active.
 */
export function withoutActiveSprint<Item extends Pick<BacklogItem, 'milestone'>>(
  items: readonly Item[],
  activeSprintName: string | null,
): { items: Item[]; hidden: number } {
  const kept = items.filter((item) => !inActiveSprint(item, activeSprintName));
  return { items: kept, hidden: items.length - kept.length };
}

/**
 * The sprint entries of a backlog task: add it to the active sprint or take it out, queue it for
 * the next sprint or take it out. `activeSprintName` is the name of the active sprint
 * (`Sprint 4 · api`), null when none is active. A task in the active sprint cannot be queued:
 * the closing queues it when it is not done.
 */
export function sprintActions(item: SprintItem, activeSprintName: string | null): SprintAction[] {
  const actions: SprintAction[] = [];
  const inActive = inActiveSprint(item, activeSprintName);
  const otherSprint =
    item.otherSprint == null
      ? null
      : `The task is in ${item.otherSprint}, a sprint of another team that is still open: take it out of that sprint first.`;
  if (activeSprintName !== null && inActive) {
    actions.push({
      key: 'remove-active',
      label: `Remove from ${activeSprintName}`,
      disabledReason: null,
      title: `Remove ${item.ref} from ${activeSprintName}?`,
      consequences: [
        'KanbAI removes the sprint milestone from the issue and posts a "removed" comment on it.',
        'The sprint closing and the reports no longer count the task. Its sprint history keeps the sprint, marked removed.',
        'Added back later, it keeps its state: Planned or Not planned.',
      ],
      confirmLabel: 'Remove from the sprint',
      done: `${item.ref} was removed from ${activeSprintName}.`,
    });
  } else if (activeSprintName !== null) {
    actions.push({
      key: 'add-active',
      label: `Add to ${activeSprintName}`,
      disabledReason:
        otherSprint ??
        (item.missingStoryPoints
          ? 'The task has no estimate, and its type requires story points: estimate it first.'
          : null),
      title: `Add ${item.ref} to ${activeSprintName}?`,
      consequences: [
        'KanbAI attaches the task to the sprint milestone. A new task joins as Not planned, with an "added" comment on the issue.',
        'A task removed from this sprint comes back with the state it had: Planned or Not planned.',
      ],
      confirmLabel: 'Add to the sprint',
      done: `${item.ref} was added to ${activeSprintName}.`,
    });
  }
  if (item.nextSprint) {
    actions.push({
      key: 'remove-next',
      label: 'Remove from the next sprint',
      disabledReason: null,
      title: `Remove ${item.ref} from the next sprint?`,
      consequences: [
        'KanbAI removes the next sprint label from the issue: the sprint start no longer preselects it.',
      ],
      confirmLabel: 'Remove from the next sprint',
      done: `${item.ref} was removed from the next sprint.`,
    });
  } else if (!inActive) {
    actions.push({
      key: 'add-next',
      label: 'Add to the next sprint',
      disabledReason: otherSprint,
      title: `Add ${item.ref} to the next sprint?`,
      consequences: [
        'KanbAI adds the next sprint label to the issue.',
        'The sprint start preselects the task; it still has to be Ready to start with the sprint.',
      ],
      confirmLabel: 'Add to the next sprint',
      done: `${item.ref} was added to the next sprint.`,
    });
  }
  return actions;
}
