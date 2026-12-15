/**
 * Native issue statuses (GitLab work item status, Premium and Ultimate). When a repository has
 * them, KanbAI reads and writes the In progress status there instead of the `status:in-progress`
 * label. A status means what its category says, whatever its name: a group may define its own
 * statuses. See `docs/forge-conventions.md`, "Native status".
 */
import { IN_PROGRESS_LABEL } from './labels.js';
import type { NativeStatus, NativeStatusCategory } from './types.js';

/** Name KanbAI prefers when it picks a status of a category: the default status of GitLab. */
const PREFERRED_NAMES: Readonly<Record<NativeStatusCategory, string>> = {
  triage: 'Triage',
  'to-do': 'To do',
  'in-progress': 'In progress',
  done: 'Done',
  canceled: "Won't do",
};

/** Whether a native status, or a status event, is in the In progress category. */
export function isNativeInProgress(
  status: Pick<NativeStatus, 'category'> | null | undefined,
): boolean {
  return status?.category === 'in-progress';
}

/**
 * Whether an open issue is marked In progress: by `status:in-progress`, or by a native status in
 * the In progress category. The label still counts where native statuses are used, so that a task
 * started before the repository had them stays In progress until KanbAI moves it to the status.
 * The status shown and the time tracking both use this rule.
 */
export function marksInProgress(labels: readonly string[], nativeInProgress: boolean): boolean {
  return labels.includes(IN_PROGRESS_LABEL) || nativeInProgress;
}

/**
 * Whether a repository whose issues can be in `statuses` uses them for the In progress status:
 * at least one status in the In progress category. An empty list (GitLab Free) does not.
 */
export function usesNativeStatus(statuses: readonly NativeStatus[] | null): boolean {
  return statuses !== null && statuses.some((status) => status.category === 'in-progress');
}

/**
 * The status KanbAI writes for a category: the one with the preferred name of the category (`In
 * progress`, `To do`, `Won't do`; case ignored), else the first of the category in the forge's
 * order. Null when no status of `statuses` is in one of `categories`; the first category with a
 * status wins.
 */
export function pickNativeStatus(
  statuses: readonly NativeStatus[],
  categories: readonly NativeStatusCategory[],
): NativeStatus | null {
  for (const category of categories) {
    const candidates = statuses.filter((status) => status.category === category);
    const preferred = PREFERRED_NAMES[category].toLowerCase();
    const named = candidates.find((status) => status.name.trim().toLowerCase() === preferred);
    const picked = named ?? candidates[0];
    if (picked !== undefined) return picked;
  }
  return null;
}
