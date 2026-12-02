import type { InferResponseType } from 'hono/client';
import type { LocationQuery } from 'vue-router';
import type { ApiClient } from '../../api.js';

type ReviewsBody = InferResponseType<ApiClient['api']['reviews']['$get'], 200>;

/** A pull/merge request of `GET /api/reviews`. */
export type PendingReview = ReviewsBody['items'][number];
/** A repository `GET /api/reviews` could not read. */
export type ReviewWarning = ReviewsBody['warnings'][number];

/** Whether the URL query hides the requests that have enough approvals (`?hideApproved=true`). */
export function hideApprovedFromQuery(query: LocationQuery): boolean {
  const value = query.hideApproved;
  return (Array.isArray(value) ? value.at(-1) : value) === 'true';
}

/** The URL query of the toggle: empty when off, so that the default URL stays clean. */
export function hideApprovedToQuery(hide: boolean): Record<string, string> {
  return hide ? { hideApproved: 'true' } : {};
}

/** `!12` for a GitLab merge request, `#12` for a GitHub pull request. */
export function requestNumber(item: Pick<PendingReview, 'repo' | 'number'>): string {
  return `${item.repo.forge === 'gitlab' ? '!' : '#'}${String(item.number)}`;
}

/** What the approvals pill of a request says, and its tooltip. */
export function approvalsLabel(item: Pick<PendingReview, 'approvedBy' | 'approved'>): {
  text: string;
  title: string;
} {
  const count = item.approvedBy.length;
  const who = count === 0 ? 'No approval yet' : `Approved by ${item.approvedBy.join(', ')}`;
  if (item.approved) {
    return { text: 'Enough approvals', title: `${who}. The forge says it can be merged.` };
  }
  return { text: `${String(count)} approval${count === 1 ? '' : 's'}`, title: `${who}.` };
}

const UNITS: readonly [Intl.RelativeTimeFormatUnit, number][] = [
  ['year', 365 * 24 * 3600],
  ['month', 30 * 24 * 3600],
  ['week', 7 * 24 * 3600],
  ['day', 24 * 3600],
  ['hour', 3600],
  ['minute', 60],
];

/** `3 days ago`, `just now`: how long a request has waited. */
export function timeAgo(timestamp: string, now: number = Date.now()): string {
  const seconds = Math.max(0, (now - Date.parse(timestamp)) / 1000);
  const format = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
  for (const [unit, size] of UNITS) {
    if (seconds >= size) return format.format(-Math.floor(seconds / size), unit);
  }
  return 'just now';
}
