/** Task history: the comments, block cycles and sprints of a task, as its detail shows them. Pure. */
import { BLOCKED_LABEL } from '../domain/labels.js';
import {
  parseSprintComment,
  parseSprintName,
  parseTaskEventComment,
} from '../domain/sprint-records.js';
import type { ForgeComment, ForgeMilestone } from '../forge/forge-client.js';
import { sprintRecordsByName } from './sprint-history.js';
import type { BlockCycle, TaskComment, TaskSprintHistory } from './tasks-read.js';

/** A comment with the KanbAI record it carries, null for a comment KanbAI did not generate. */
export function toTaskComment(comment: ForgeComment): TaskComment {
  const record = parseSprintComment(comment.body) ?? parseTaskEventComment(comment.body);
  return { ...comment, generated: record !== null, record };
}

const time = (timestamp: string): number => Date.parse(timestamp);

/**
 * Block cycles from the `blocked` label events. Each cycle takes the reason of the
 * `KanbAI · Blocked` comment posted during it (after the previous unblock, up to its own unblock)
 * nearest to the time the label was added.
 */
export function blockHistory(
  labelEvents: readonly {
    readonly label: string;
    readonly action: 'added' | 'removed';
    readonly actor: string;
    readonly createdAt: string;
  }[],
  comments: readonly TaskComment[],
  blockedNow: boolean,
): BlockCycle[] {
  const cycles: {
    blockedAt: string | null;
    blockedBy: string | null;
    unblockedAt: string | null;
    unblockedBy: string | null;
  }[] = [];
  const events = labelEvents
    .filter((event) => event.label === BLOCKED_LABEL)
    .sort((a, b) => time(a.createdAt) - time(b.createdAt));
  for (const event of events) {
    const open = cycles.at(-1);
    const isOpen = open !== undefined && open.unblockedAt === null;
    if (event.action === 'added' && !isOpen) {
      cycles.push({
        blockedAt: event.createdAt,
        blockedBy: event.actor,
        unblockedAt: null,
        unblockedBy: null,
      });
    } else if (event.action === 'removed' && isOpen) {
      open.unblockedAt = event.createdAt;
      open.unblockedBy = event.actor;
    }
  }
  const last = cycles.at(-1);
  if (blockedNow && (last === undefined || last.unblockedAt !== null)) {
    cycles.push({ blockedAt: null, blockedBy: null, unblockedAt: null, unblockedBy: null });
  }

  const blockedComments = comments.flatMap((comment) =>
    comment.record?.kind === 'blocked'
      ? [{ at: time(comment.createdAt), reason: comment.record.reason }]
      : [],
  );
  return cycles.map((cycle, index) => {
    const after = index === 0 ? -Infinity : time(cycles[index - 1]?.unblockedAt ?? '');
    const until = cycle.unblockedAt === null ? Infinity : time(cycle.unblockedAt);
    const target = cycle.blockedAt === null ? until : time(cycle.blockedAt);
    let nearest: { at: number; reason: string | null } | null = null;
    for (const comment of blockedComments) {
      if (!(comment.at > after && comment.at <= until)) continue;
      if (nearest === null || Math.abs(comment.at - target) < Math.abs(nearest.at - target)) {
        nearest = comment;
      }
    }
    return { ...cycle, reason: nearest?.reason ?? null };
  });
}

/**
 * Sprint history from the sprint comments, one entry per sprint they mention, plus the sprint
 * milestone the issue is attached to (Not planned: it has no start comment). When a sprint has
 * several comments of a kind, the last one wins (`sprintRecordsByName`).
 */
export function sprintHistory(
  comments: readonly TaskComment[],
  milestone: string | null,
  milestones: readonly ForgeMilestone[],
): TaskSprintHistory[] {
  const current = milestone === null ? null : parseSprintName(milestone);
  const byName = sprintRecordsByName(comments, current === null ? [] : [current]);
  return [...byName].map(([title, records]) => ({
    sprint: records.sprint,
    team: records.team,
    milestoneState: milestones.find((candidate) => candidate.title === title)?.state ?? null,
    current: milestone === title,
    start: records.start,
    added: records.added,
    removed: records.removed !== null && milestone !== title,
    closing: records.closing,
    corrupted: records.corrupted,
    notPlanned: !records.planned,
  }));
}
