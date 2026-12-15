/**
 * Native issue statuses (GitLab work item status, Premium and Ultimate). When a repository has
 * them, KanbAI reads and writes the In progress status there instead of the `status:in-progress`
 * label. A status means what its category says, whatever its name: a group may define its own
 * statuses. See `docs/forge-conventions.md`, "Native status".
 */
import type { NativeStatus, NativeStatusCategory } from './types.js';

/** Name KanbAI prefers when it picks a status of a category: the default status of GitLab. */
const PREFERRED_NAMES: Readonly<Record<NativeStatusCategory, string>> = {
  triage: 'Triage',
  'to-do': 'To do',
  'in-progress': 'In progress',
  done: 'Done',
  canceled: "Won't do",
};

/** Whether the status is in the In progress category. Null and undefined are not. */
export function isNativeInProgress(status: NativeStatus | null | undefined): boolean {
  return status?.category === 'in-progress';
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
