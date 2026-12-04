import { rulesForType, rulesTeams, type RepoRules } from '../config/repo-rules.js';
import { isStoryPointsLabel, READY_LABEL, storyPointsLabel } from '../domain/labels.js';
import { formatApprovalsResetComment, parseTaskEventComment } from '../domain/sprint-records.js';
import { deriveTask, type TaskFacts } from '../domain/task.js';
import type { IssueSnapshot } from '../domain/types.js';
import type { ForgeClient, ForgeLabelEvent, ForgeReaction } from '../forge/forge-client.js';
import { sameLabelName } from './labels.js';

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
 *   Ready and has it; leaves the labels alone otherwise. On GitHub, where label names ignore case,
 *   a case variant (`Ready`) counts as the `ready` label;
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
 * The raw facts the content-change rule is computed from: the last title or body edit
 * (`ForgeClient.getTextChangedAt`) and every label event (`ForgeClient.listLabelEvents`).
 */
export interface ContentChangeFacts {
  readonly textChangedAt: string;
  readonly labelEvents: readonly ForgeLabelEvent[];
}

/** Reads the `ContentChangeFacts` of an issue from the forge, both at the same time. */
export async function readContentChangeFacts(
  forge: ForgeClient,
  repoPath: string,
  number: number,
): Promise<ContentChangeFacts> {
  const [textChangedAt, labelEvents] = await Promise.all([
    forge.getTextChangedAt(repoPath, number),
    forge.listLabelEvents(repoPath, number),
  ]);
  return { textChangedAt, labelEvents };
}

/**
 * The content-change rule: the time of the last content change of an issue, which is its
 * creation, a title edit, a body edit, or an `sp:*` label added or removed. Other label changes,
 * comments, assignees, milestones and state changes do not count. The `sp:*` label events of
 * `ignored` are no content change either (the carry-overs of a sprint closing).
 */
export function computeContentChangedAt(
  facts: ContentChangeFacts,
  ignored: ReadonlySet<ForgeLabelEvent> = new Set(),
): string {
  return facts.labelEvents
    .filter((event) => isStoryPointsLabel(event.label) && !ignored.has(event))
    .map((event) => event.createdAt)
    .reduce((a, b) => (Date.parse(b) > Date.parse(a) ? b : a), facts.textChangedAt);
}

/**
 * The last content change that approvals are compared with: `computeContentChangedAt`, except
 * that the `sp:*` labels a sprint closing carried over (its Remaining SP became the estimate) are
 * no content change, so that a re-estimate at closing keeps the approvals. A carry-over is a
 * `KanbAI · Estimate carried over` comment followed by the removal of other `sp:*` labels and the
 * addition of the label it announced (see `carryOverEvents`). The `Content changed before` the
 * comment records is not trusted: anyone can post that comment with any date. Comments are read
 * only when a 👍 of `reactions` would otherwise be stale, always when `reactions` is left out (a
 * closing recording the change before its own label).
 */
export async function readContentChangedAt(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  reactions?: readonly ForgeReaction[],
): Promise<string> {
  const facts = await readContentChangeFacts(forge, repoPath, issue.number);
  return carriedOverContentChange(forge, repoPath, issue, facts, reactions);
}

/** The rest of `readContentChangedAt`, from the `facts` already read. */
async function carriedOverContentChange(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  facts: ContentChangeFacts,
  reactions?: readonly ForgeReaction[],
): Promise<string> {
  const raw = computeContentChangedAt(facts);
  const rawTime = Date.parse(raw);
  if (
    reactions !== undefined &&
    !reactions.some((reaction) => !(Date.parse(reaction.createdAt) > rawTime))
  )
    return raw;
  const comments = await forge.listComments(repoPath, issue.number);
  const carryOvers = comments.flatMap((comment) => {
    const record = parseTaskEventComment(comment.body);
    return record?.kind === 'estimate-carried-over'
      ? [{ createdAt: comment.createdAt, label: storyPointsLabel(record.estimate) }]
      : [];
  });
  if (carryOvers.length === 0) return raw;
  const estimateEvents = facts.labelEvents.filter((event) => isStoryPointsLabel(event.label));
  return computeContentChangedAt(facts, carryOverEvents(carryOvers, estimateEvents));
}

/**
 * The `sp:*` label events of the carry-overs: for each `KanbAI · Estimate carried over` comment,
 * oldest first, the events from its creation on, while they remove another `sp:*` label, up to the
 * addition of the label it announced. A carry-over whose label was never added, or whose run is
 * cut by another `sp:*` change, claims nothing: those changes stay content changes.
 */
function carryOverEvents(
  carryOvers: readonly { readonly createdAt: string; readonly label: string }[],
  estimateEvents: readonly ForgeLabelEvent[],
): Set<ForgeLabelEvent> {
  const carried = new Set<ForgeLabelEvent>();
  const sorted = [...carryOvers].sort((a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt));
  for (const carryOver of sorted) {
    const since = Date.parse(carryOver.createdAt);
    const run: ForgeLabelEvent[] = [];
    for (const event of estimateEvents) {
      if (Date.parse(event.createdAt) < since || carried.has(event)) continue;
      if (event.action === 'removed' && event.label !== carryOver.label) {
        run.push(event);
        continue;
      }
      if (event.action === 'added' && event.label === carryOver.label) {
        for (const claimed of [...run, event]) carried.add(claimed);
      }
      break;
    }
  }
  return carried;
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
    const [listed, facts] = await Promise.all([
      forge.listApprovalReactions(repoPath, issue.number),
      readContentChangeFacts(forge, repoPath, issue.number),
    ]);
    reactions = listed;
    contentChangedAt = await carriedOverContentChange(forge, repoPath, issue, facts, reactions);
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
  // On GitHub, `Ready` is the `ready` label (a case conflict provisioning reports): adding `ready`
  // again would attach nothing and repeat on every read.
  const hasReadyLabel = issue.labels.some((label) => sameLabelName(forge, label, READY_LABEL));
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
