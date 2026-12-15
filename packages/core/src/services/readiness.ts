import { rulesForType, rulesTeams, type RepoRules } from '../config/repo-rules.js';
import { IN_PROGRESS_LABEL, READY_LABEL } from '../domain/labels.js';
import { isNativeInProgress, pickNativeStatus, usesNativeStatus } from '../domain/native-status.js';
import { deriveTask, type TaskFacts } from '../domain/task.js';
import type { IssueSnapshot } from '../domain/types.js';
import type { ForgeClient } from '../forge/forge-client.js';
import { sameLabelName } from './labels.js';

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
  | { readonly code: 'unknown-team'; readonly team: string; readonly message: string };

export type ReadyBlockerCode = ReadyBlocker['code'];

export interface Readiness {
  readonly ready: boolean;
  /** Every reason the task is not Ready, empty when it is. */
  readonly reasons: readonly ReadyBlocker[];
}

/**
 * Ready for work = open, not blocked, a Definition of Done section, exactly one type label whose
 * type the rules define, and in a repository with teams exactly one team label whose team the
 * rules declare. Computed from the current rules every time, so a rule change takes effect on the
 * next computation.
 */
export function computeReady(input: {
  readonly facts: TaskFacts;
  readonly rules: RepoRules;
}): Readiness {
  const { facts, rules } = input;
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
  } else if (rulesForType(rules, facts.type) === null) {
    reasons.push({
      code: 'unknown-type',
      type: facts.type,
      message: `The type "${facts.type}" is not defined in .kanbai.yaml.`,
    });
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

/**
 * Computes Ready for work for `issue` and brings its `ready` label in line with it: adds the label
 * when the task is Ready and lacks it, removes it when the task is not Ready and has it; leaves the
 * labels alone otherwise. On GitHub, where label names ignore case, a case variant (`Ready`)
 * counts as the `ready` label. Nothing is written when the forge is already in line.
 */
export async function syncReadiness(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  rules: RepoRules,
): Promise<Readiness> {
  const readiness = readReadiness(issue, rules);
  await writeReadiness(forge, repoPath, issue, readiness);
  return readiness;
}

/**
 * The computation of `syncReadiness`: Ready for work for `issue`, without writing anything. Pass
 * the result to `writeReadiness` to bring the forge in line.
 */
export function readReadiness(issue: IssueSnapshot, rules: RepoRules): Readiness {
  const facts = deriveTask(issue, Object.keys(rules.types), rulesTeams(rules));
  return computeReady({ facts, rules });
}

/**
 * The write of `syncReadiness` (see there): the `ready` label, from what `readReadiness` computed
 * for the same snapshot of `issue`. In a repository with native statuses, it also moves an open
 * issue that still has `status:in-progress` to the native status (`migrateInProgressLabel`).
 */
export async function writeReadiness(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
  readiness: Readiness,
): Promise<void> {
  await migrateInProgressLabel(forge, repoPath, issue);
  // On GitHub, `Ready` is the `ready` label (a case conflict provisioning reports): adding `ready`
  // again would attach nothing and repeat on every read.
  const hasReadyLabel = issue.labels.some((label) => sameLabelName(forge, label, READY_LABEL));
  if (readiness.ready && !hasReadyLabel) {
    await forge.addLabels(repoPath, issue.number, [READY_LABEL]);
  } else if (!readiness.ready && hasReadyLabel) {
    await forge.removeLabels(repoPath, issue.number, [READY_LABEL]);
  }
}

/**
 * In a repository with native statuses, an open issue that still has `status:in-progress` (started
 * before the repository had them, or labelled by hand) is moved to them: an In progress status
 * unless it has one already, then the label goes. The status is written first, so that a failure in
 * between leaves the task In progress. Nothing is read or written for another issue. Returns
 * whether it wrote.
 */
export async function migrateInProgressLabel(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
): Promise<boolean> {
  if (
    issue.state !== 'open' ||
    issue.status === undefined ||
    !issue.labels.includes(IN_PROGRESS_LABEL) ||
    forge.listNativeStatuses === undefined
  ) {
    return false;
  }
  const statuses = await forge.listNativeStatuses(repoPath);
  if (statuses === null || !usesNativeStatus(statuses)) return false;
  if (!isNativeInProgress(issue.status)) {
    const status = pickNativeStatus(statuses, ['in-progress']);
    if (status === null) return false;
    await forge.updateIssue(repoPath, issue.number, { status: status.id });
  }
  await forge.removeLabels(repoPath, issue.number, [IN_PROGRESS_LABEL]);
  return true;
}
