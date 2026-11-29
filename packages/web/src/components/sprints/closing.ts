import type { InferResponseType } from 'hono/client';
import { z } from 'zod';
import type { ApiClient } from '../../api.js';

type Closing = ApiClient['api']['sprints']['active']['closing'];

/** `GET /api/sprints/active/closing`. */
export type ClosingPreparation = InferResponseType<Closing['$get'], 200>;
/** A task of the active sprint, as the closing form shows it. */
export type ClosingTask = ClosingPreparation['tasks'][number];
/** `POST /api/sprints/active/closing/validate`. */
export type ClosingValidation = InferResponseType<Closing['validate']['$post'], 200>;
export type ClosingCheck = ClosingValidation['checks'][number];
export type ClosingViolation = ClosingCheck['violations'][number];
/** `POST /api/sprints/active/close`. */
export type CloseResult = InferResponseType<
  ApiClient['api']['sprints']['active']['close']['$post'],
  200
>;
export type RepoCloseProgress = CloseResult['repos'][number];

/** Tolerance of the server when it compares story points (`CLOSING_SP_TOLERANCE`). */
export const SP_TOLERANCE = 1e-9;

/** How long the form waits after the last keystroke before the server checks the entries. */
export const VALIDATE_DELAY_MS = 300;

/** Key of a task in the form: `host/path#number`, case-insensitive like the server. */
export function taskKey(ref: {
  readonly repo: { readonly host: string; readonly path: string };
  readonly number: number;
}): string {
  return `${ref.repo.host}/${ref.repo.path}#${String(ref.number)}`.toLowerCase();
}

/** `path#number`, the short reference shown to the user. */
export function shortRef(ref: {
  readonly repo: { readonly path: string };
  readonly number: number;
}): string {
  return `${ref.repo.path}#${String(ref.number)}`;
}

/** What the user typed for one task. */
export interface EntryDraft {
  done: string;
  remaining: string;
  comment: string;
}

/** The draft a task starts with: Remaining 0 for a Done task, the rest empty. */
export function initialDraft(task: Pick<ClosingTask, 'status'>): EntryDraft {
  return { done: '', remaining: task.status === 'done' ? '0' : '', comment: '' };
}

/**
 * Story points typed in a field: `null` when empty, `undefined` when not a number (the field
 * says so, and the server is sent `null`). Negative numbers are kept, for the server to refuse.
 */
export function parseSp(text: string): number | null | undefined {
  const trimmed = text.trim();
  if (trimmed === '') return null;
  const value = Number(trimmed.replace(',', '.'));
  return Number.isFinite(value) ? value : undefined;
}

/**
 * The comment field is shown when the revised total the server computed differs from the
 * estimate at start (a missing estimate counts 0), or when the server asks for a comment.
 */
export function needsComment(task: ClosingTask, check: ClosingCheck | undefined): boolean {
  if (check === undefined) return false;
  if (check.violations.some((violation) => violation.code === 'comment-required')) return true;
  if (check.revisedTotal === null) return false;
  return Math.abs(check.revisedTotal - (task.estimateAtStart ?? 0)) > SP_TOLERANCE;
}

/** The field of the form a violation is about. */
export type ViolationField = 'done' | 'remaining' | 'comment' | 'task';

const FIELD_OF: Readonly<Record<string, ViolationField>> = {
  'done-required': 'done',
  'done-invalid': 'done',
  'done-negative': 'done',
  'remaining-required': 'remaining',
  'remaining-invalid': 'remaining',
  'remaining-must-be-positive': 'remaining',
  'remaining-must-be-zero': 'remaining',
  'comment-required': 'comment',
};

export function fieldOf(violation: Pick<ClosingViolation, 'code'>): ViolationField {
  return FIELD_OF[violation.code] ?? 'task';
}

/** `1 repository`, `3 repositories`. */
export function plural(count: number, one: string, many: string): string {
  return `${String(count)} ${count === 1 ? one : many}`;
}

const progressSchema = z.array(
  z.object({
    repo: z.object({ forge: z.string(), host: z.string(), path: z.string() }),
    commented: z.array(z.number()),
    milestoneClosed: z.boolean(),
    complete: z.boolean(),
  }),
);

/** `details.progress` of a 502 `sprint-close-incomplete`; null when it cannot be read. */
export function closeProgressOf(details: unknown): RepoCloseProgress[] | null {
  const parsed = z.object({ progress: progressSchema }).safeParse(details);
  return parsed.success ? (parsed.data.progress as RepoCloseProgress[]) : null;
}

/** `details.checks` of a 422 `invalid-entries`; null when it cannot be read. */
export function invalidChecksOf(details: unknown): ClosingCheck[] | null {
  const parsed = z.object({ checks: z.array(z.unknown()) }).safeParse(details);
  return parsed.success ? (parsed.data.checks as ClosingCheck[]) : null;
}
