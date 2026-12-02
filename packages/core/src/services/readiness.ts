import { rulesForType, rulesTeams, type RepoRules } from '../config/repo-rules.js';
import { READY_LABEL, storyPointsLabel } from '../domain/labels.js';
import { formatApprovalsResetComment, parseTaskEventComment } from '../domain/sprint-records.js';
import { deriveTask, type TaskFacts } from '../domain/task.js';
import type { IssueSnapshot } from '../domain/types.js';
import type { ForgeClient, ForgeReaction } from '../forge/forge-client.js';

/** The 👍 of an issue, split into those that count and those given before the last content change. */
export interface Approvals {
  /** 👍 created strictly after the last content change, oldest first. */
  readonly valid: readonly ForgeReaction[];
  /** 👍 created at or before the last content change, oldest first. They no longer count. */
  readonly stale: readonly ForgeReaction[];
}

/** Why a task is not Ready for work. */
export type ReadyBlocker =
  | { readonly code: 'closed'; readonly message: string }
  | { readonly code: 'blocked'; readonly message: string }
  | { readonly code: 'missing-dod'; readonly message: string }
  | { readonly code: 'missing-type'; readonly message: string }
  | { readonly code: 'multiple-types'; readonly message: string }
  | { readonly code: 'unknown-type'; readonly type: string; readonly message: string }
  | { readonly code: 'missing-team'; readonly message: string }
  | { readonly code: 'multiple-teams'; readonly message: string }
  | { readonly code: 'unknown-team'; readonly team: string; readonly message: string }
  | {
      readonly code: 'missing-approvals';
      readonly have: number;
      readonly need: number;
      readonly message: string;
    };

export type ReadyBlockerCode = ReadyBlocker['code'];

export interface Readiness {
  readonly ready: boolean;
  /** Every reason the task is not Ready, empty when it is. */
  readonly reasons: readonly ReadyBlocker[];
}

/**
 * Splits the 👍 of an issue, the author's included (anyone may approve). A 👍 is valid
 * when created strictly after `contentChangedAt`, stale otherwise.
 */
export function computeApprovals(input: {
  readonly reactions: readonly ForgeReaction[];
  readonly contentChangedAt: string;
}): Approvals {
  const changedAt = Date.parse(input.contentChangedAt);
  const sorted = [...input.reactions].sort(
    (a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt),
  );
  return {
    valid: sorted.filter((reaction) => Date.parse(reaction.createdAt) > changedAt),
    stale: sorted.filter((reaction) => !(Date.parse(reaction.createdAt) > changedAt)),
  };
}

/**
 * Ready for work = open, not blocked, a Definition of Done section, exactly one type label whose type the rules define, in a
 * repository with teams exactly one team label whose team the rules declare, and at least as many
 * valid approvals as that type requires. Computed from the current rules every
 * time, so a rule change takes effect on the next computation.
 */
export function computeReady(input: {
  readonly facts: TaskFacts;
  readonly rules: RepoRules;
  /** Number of valid approvals (see `computeApprovals`). */
  readonly validApprovals: number;
}): Readiness {
  const { facts, rules, validApprovals } = input;
  const reasons: ReadyBlocker[] = [];
  if (facts.status === 'done' || facts.status === 'abandoned') {
    reasons.push({ code: 'closed', message: 'The issue is closed.' });
  }
  if (facts.blocked) {
    reasons.push({ code: 'blocked', message: 'The task is blocked.' });
  }
  const codes = new Set(facts.anomalies.map((anomaly) => anomaly.code));
  if (codes.has('missing-dod')) {
    reasons.push({
      code: 'missing-dod',
      message: 'The issue has no Definition of Done section.',
    });
  }
  const teams = rulesTeams(rules);
  if (teams !== null) {
    if (facts.team === null) {
      reasons.push(
        codes.has('multiple-teams')
          ? { code: 'multiple-teams', message: 'The issue has several team labels.' }
          : { code: 'missing-team', message: 'The issue has no team:* label.' },
      );
    } else if (!teams.includes(facts.team)) {
      reasons.push({
        code: 'unknown-team',
        team: facts.team,
        message: `The team "${facts.team}" is not declared in .kanbai.yaml.`,
      });
    }
  }
  if (facts.type === null) {
    if (codes.has('multiple-types')) {
      reasons.push({ code: 'multiple-types', message: 'The issue has several type labels.' });
    } else {
      reasons.push({ code: 'missing-type', message: 'The issue has no type:* label.' });
    }
  } else {
    const rule = rulesForType(rules, facts.type);
    if (rule === null) {
      reasons.push({
        code: 'unknown-type',
        type: facts.type,
        message: `The type "${facts.type}" is not defined in .kanbai.yaml.`,
      });
    } else if (validApprovals < rule.approvals) {
      reasons.push({
        code: 'missing-approvals',
        have: validApprovals,
        need: rule.approvals,
        message: `${String(validApprovals)} of ${String(rule.approvals)} required approvals.`,
      });
    }
  }
  return { ready: reasons.length === 0, reasons };
}

/**
 * The local calendar date (`YYYY-MM-DD`) of an ISO 8601 timestamp, in `timeZone` (an IANA name)
 * or in the system time zone when left out.
 */
export function localDate(timestamp: string, timeZone?: string): string {
  const date = new Date(timestamp);
  if (Number.isNaN(date.getTime())) throw new RangeError(`Invalid timestamp: ${timestamp}.`);
  const parts = new Intl.DateTimeFormat('en-US', {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    ...(timeZone === undefined ? {} : { timeZone }),
  }).formatToParts(date);
  const part = (type: Intl.DateTimeFormatPartTypes): string =>
    parts.find((candidate) => candidate.type === type)?.value ?? '';
  return `${part('year').padStart(4, '0')}-${part('month')}-${part('day')}`;
}

export interface SyncReadinessOptions {
  /** IANA time zone of the reset comment date. The system time zone when left out. */
  readonly timeZone?: string;
}

export interface SyncReadinessResult {
  readonly ready: boolean;
  readonly approvals: Approvals & {
    /** Approvals the task type requires, null when the type is missing or unknown. */
    readonly required: number | null;
  };
  readonly reasons: readonly ReadyBlocker[];
}

/**
 * Computes Ready for work for `issue` and brings the forge in line with it:
 * - adds the `ready` label when the task is Ready and lacks it, removes it when the task is not
 *   Ready and has it; leaves the labels alone otherwise;
 * - when stale 👍 exist on an open issue, posts the approvals reset comment dated with the local
 *   date of the last content change, unless a reset comment with that date is already on the
 *   issue, or a reset comment was posted after that change (by a teammate in another time zone,
 *   whose date differs). Closed issues get no reset comment: nobody approves them any more.
 * Nothing is written when the forge is already in line.
 */
export async function syncReadiness(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  rules: RepoRules,
  options: SyncReadinessOptions = {},
): Promise<SyncReadinessResult> {
  const readiness = await readReadiness(forge, repoPath, issue, rules);
  await writeReadiness(forge, repoPath, issue, readiness, options);
  const { ready, approvals, reasons } = readiness;
  return { ready, approvals, reasons };
}

/** What `readReadiness` computes: the `syncReadiness` result and the last content change. */
export interface ReadinessRead extends SyncReadinessResult {
  /**
   * The last content change approvals were compared with, null when the issue has no 👍: nothing
   * depends on it then, so it is not read.
   */
  readonly contentChangedAt: string | null;
}

/**
 * The last content change that approvals are compared with: `ForgeClient.getContentChangedAt`,
 * except when that change is the `sp:*` label a sprint closing carried over (its Remaining SP
 * became the estimate): the addition of the label the last `KanbAI · Estimate carried over`
 * comment announced, after that comment. The comment records the content change before the label,
 * which is used instead, so that a re-estimate at closing keeps the approvals. Comments are read only when a 👍 of `reactions` would otherwise be stale,
 * always when `reactions` is left out (a closing recording the change before its own label).
 */
export async function readContentChangedAt(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  reactions?: readonly ForgeReaction[],
): Promise<string> {
  const raw = await forge.getContentChangedAt(repoPath, issue.number);
  return carriedOverContentChange(forge, repoPath, issue, raw, reactions);
}

/** The rest of `readContentChangedAt`, from `raw`, the change `getContentChangedAt` gave. */
async function carriedOverContentChange(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  raw: string,
  reactions?: readonly ForgeReaction[],
): Promise<string> {
  const rawTime = Date.parse(raw);
  if (
    reactions !== undefined &&
    !reactions.some((reaction) => !(Date.parse(reaction.createdAt) > rawTime))
  )
    return raw;
  const estimate = deriveTask(issue, []).estimate;
  const comments = await forge.listComments(repoPath, issue.number);
  for (const comment of [...comments].reverse()) {
    const record = parseTaskEventComment(comment.body);
    if (record?.kind !== 'estimate-carried-over') continue;
    if (record.estimate !== estimate) return raw;
    // Only while the label it announced is the last content change.
    const label = storyPointsLabel(record.estimate);
    const events = await forge.listLabelEvents(repoPath, issue.number);
    const carried = events.some(
      (event) =>
        event.action === 'added' &&
        event.label === label &&
        Date.parse(event.createdAt) === rawTime &&
        Date.parse(event.createdAt) >= Date.parse(comment.createdAt),
    );
    return carried ? record.contentChangedBefore : raw;
  }
  return raw;
}

/**
 * The reads of `syncReadiness`: computes Ready for work for `issue` without writing anything.
 * Pass the result to `writeReadiness` to bring the forge in line. When the snapshot says the
 * issue has no 👍 (`approvalReactionCount` 0), neither the reactions nor the content changes are
 * read; otherwise both are read at the same time.
 */
export async function readReadiness(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  rules: RepoRules,
): Promise<ReadinessRead> {
  let reactions: readonly ForgeReaction[] = [];
  let contentChangedAt: string | null = null;
  if (issue.approvalReactionCount !== 0) {
    const [listed, raw] = await Promise.all([
      forge.listApprovalReactions(repoPath, issue.number),
      forge.getContentChangedAt(repoPath, issue.number),
    ]);
    reactions = listed;
    contentChangedAt = await carriedOverContentChange(forge, repoPath, issue, raw, reactions);
  }
  const approvals =
    contentChangedAt === null
      ? { valid: [], stale: [] }
      : computeApprovals({ reactions, contentChangedAt });
  const facts = deriveTask(issue, Object.keys(rules.types), rulesTeams(rules));
  const { ready, reasons } = computeReady({
    facts,
    rules,
    validApprovals: approvals.valid.length,
  });
  const rule = facts.type === null ? null : rulesForType(rules, facts.type);
  return {
    ready,
    approvals: { ...approvals, required: rule?.approvals ?? null },
    reasons,
    contentChangedAt,
  };
}

/**
 * The writes of `syncReadiness` (see there): the `ready` label and the approvals reset comment,
 * from what `readReadiness` computed for the same snapshot of `issue`.
 */
export async function writeReadiness(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  readiness: ReadinessRead,
  options: SyncReadinessOptions = {},
): Promise<void> {
  const { ready, approvals, contentChangedAt } = readiness;
  const hasReadyLabel = issue.labels.includes(READY_LABEL);
  if (ready && !hasReadyLabel) {
    await forge.addLabels(repoPath, issue.number, [READY_LABEL]);
  } else if (!ready && hasReadyLabel) {
    await forge.removeLabels(repoPath, issue.number, [READY_LABEL]);
  }

  if (approvals.stale.length > 0 && contentChangedAt !== null && issue.state === 'open') {
    const date = localDate(contentChangedAt, options.timeZone);
    const comments = await forge.listComments(repoPath, issue.number);
    const changedAt = Date.parse(contentChangedAt);
    const alreadyPosted = comments.some((comment) => {
      const record = parseTaskEventComment(comment.body);
      return (
        record?.kind === 'approvals-reset' &&
        (record.date === date || Date.parse(comment.createdAt) >= changedAt)
      );
    });
    if (!alreadyPosted) {
      await forge.createComment(repoPath, issue.number, formatApprovalsResetComment(date));
    }
  }
}
