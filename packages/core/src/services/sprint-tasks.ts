import type { RepoRules } from '../config/repo-rules.js';
import { nextSprintLabel } from '../domain/labels.js';
import { formatMilestoneDescription } from '../domain/sprint-records.js';
import type { TaskFacts } from '../domain/task.js';
import type { IssueSnapshot, RepoRef } from '../domain/types.js';
import type { ForgeClient, ForgeMilestone } from '../forge/forge-client.js';
import type { ReadyBlocker } from './readiness.js';
import { sprintRecordsOf } from './sprint-history.js';
import { sprintMilestoneTitle } from './sprint-model.js';

// What the start and the mid-sprint addition share. Internal to the sprint service.

/** A task read from the forge (never from a cache). */
export interface ReadTask {
  readonly ok: true;
  readonly repo: RepoRef;
  readonly client: ForgeClient;
  readonly rules: RepoRules;
  readonly issue: IssueSnapshot;
  readonly facts: TaskFacts;
  /** The team of the task when it is another team than the user's (`isOtherTeam`), else null. */
  readonly otherTeam: string | null;
}

/** A task read from the forge (never from a cache), with its readiness. */
export interface InspectedTask extends ReadTask {
  readonly ready: boolean;
  readonly reasons: readonly ReadyBlocker[];
}

/** A task that could not be inspected, and why. */
export interface Unavailable {
  readonly ok: false;
  readonly message: string;
}

/** Creates the milestone of `sprint` in `repo` when missing. Returns whether it was created. */
export async function ensureMilestone(
  repo: RepoRef,
  client: ForgeClient,
  existing: readonly ForgeMilestone[],
  sprint: number,
  team: string | null,
  startedOn: string,
): Promise<{ created: boolean; milestone: ForgeMilestone }> {
  const title = sprintMilestoneTitle(sprint, team);
  const found = existing.find((milestone) => milestone.title === title);
  if (found !== undefined) return { created: false, milestone: found };
  const milestone = await client.createMilestone(repo.path, {
    title,
    description: formatMilestoneDescription({ startedOn }),
    startDate: startedOn,
  });
  return { created: true, milestone };
}

/** Whether the issue has a KanbAI start or added comment for `sprint` of `team`. */
export async function hasSprintComment(
  client: ForgeClient,
  repo: RepoRef,
  number: number,
  sprint: number,
  team: string | null,
  kinds: readonly ('start' | 'added')[],
): Promise<boolean> {
  const records = sprintRecordsOf(await client.listComments(repo.path, number), sprint, team);
  return kinds.some((kind) => records[kind] !== null);
}

/**
 * A task that enters a sprint of `team` (the start, or the mid-sprint addition) is no longer
 * queued for its next sprint: removes the next sprint label of the team when the task has it.
 */
export async function leaveNextSprintQueue(
  client: ForgeClient,
  repo: RepoRef,
  issue: IssueSnapshot,
  facts: TaskFacts,
  team: string | null,
): Promise<void> {
  if (facts.nextSprintTeams.includes(team)) {
    await client.removeLabels(repo.path, issue.number, [nextSprintLabel(team)]);
  }
}
