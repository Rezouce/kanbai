import { IN_PROGRESS_LABEL } from '../domain/labels.js';
import { isNativeInProgress, pickNativeStatus, usesNativeStatus } from '../domain/native-status.js';
import type { IssueSnapshot, NativeStatus, NativeStatusCategory } from '../domain/types.js';
import type { ForgeClient } from '../forge/forge-client.js';

/*
 * Native statuses (GitLab work item status) as the services write them. See
 * docs/forge-conventions.md, "Native status".
 */

/**
 * The native status to set on `issue` for one of `categories`: the status of the first category
 * that has one (`pickNativeStatus`), or null when the repository has none in those categories.
 * Undefined when the repository does not use native statuses (the forge reads none, or the
 * project has none with an In progress category): KanbAI then works with labels and the state.
 */
export async function nativeStatusToSet(
  client: ForgeClient,
  repoPath: string,
  issue: Pick<IssueSnapshot, 'status'>,
  categories: readonly NativeStatusCategory[],
): Promise<NativeStatus | null | undefined> {
  if (issue.status === undefined || client.listNativeStatuses === undefined) return undefined;
  const statuses = await client.listNativeStatuses(repoPath);
  if (statuses === null || !usesNativeStatus(statuses)) return undefined;
  return pickNativeStatus(statuses, categories);
}

/**
 * In a repository with native statuses, an open issue that still has `status:in-progress` (started
 * before the repository had them, or labelled by hand) is moved to them: an In progress status
 * unless it has one already, then the label goes. The status is written first, so that a failure in
 * between leaves the task In progress. Nothing is read or written for another issue, nor for an
 * issue without status.
 */
export async function migrateInProgressLabel(
  forge: ForgeClient,
  repoPath: string,
  issue: IssueSnapshot,
): Promise<void> {
  if (issue.state !== 'open' || !issue.labels.includes(IN_PROGRESS_LABEL)) return;
  // No status at all: a project without statuses (GitLab Free), where every issue has one
  // otherwise. Its statuses are not asked for on every read of a labelled task.
  if (issue.status === null) return;
  const status = await nativeStatusToSet(forge, repoPath, issue, ['in-progress']);
  if (status === undefined || status === null) return;
  if (!isNativeInProgress(issue.status)) {
    await forge.updateIssue(repoPath, issue.number, { status: status.id });
  }
  await forge.removeLabels(repoPath, issue.number, [IN_PROGRESS_LABEL]);
}
