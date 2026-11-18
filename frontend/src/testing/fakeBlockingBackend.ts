import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'
import { emptyHistory, statusTargetsOf, type FakeTaskBackend } from './fakeTaskBackend'

/**
 * Fake blocking / unblocking API (TASK 041 / 042 / 043 contract, see
 * tests/Functional/TaskBlocking/TaskBlockingApiTest.php, tests/Functional/TaskUnblocking/TaskUnblockingApiTest.php
 * and tests/Functional/BlockedTaskRestrictions/BlockedTaskRestrictionsApiTest.php), installed on top
 * of installTaskBackend (it reads and mutates the same details and histories, IN PLACE: a Kanban
 * fake sharing the detail objects sees the change). Only POST /api/tasks/{id}/block and
 * POST /api/tasks/{id}/unblock are answered here, any other request is passed to the previous fetch.
 *
 * POST /api/tasks/{id}/block {"comment": string}:
 * - 404 {"error": "Task not found."}: unknown task;
 * - the refusal of `blockRefusals[id]` when set (e.g. stale page), nothing changed;
 * - 422 {"error"}: comment missing, not a string or blank;
 * - 409 {"error"}: Done task, task outside the active sprint (`tasks.activeSprintTaskIds`), task
 *   already blocked;
 * - 200 the task JSON: blocked true, readyForWork false, status and assignees unchanged; a blockage
 *   {id, comment, blockedAt: BLOCKED_AT, blockedBy: me, unblockedAt: null, unblockedBy: null} is
 *   appended to the detail `blockages` and to the history `blockages`; the detail actions are
 *   recomputed (App\Service\Task\TaskActions: no status target, no assignment, no blocking, unblock).
 *
 * POST /api/tasks/{id}/unblock, optional body {"assignment": null | "self" | "replace_first"}:
 * - 404 unknown task; the refusal of `unblockRefusals[id]` when set;
 * - 422 {"error"}: assignment not null, "self" or "replace_first";
 * - 409 {"error", "code": "task_not_blocked"}: the task is not blocked;
 * - the current developer (`tasks.me`) is assigned: the choice is ignored, the task is unblocked;
 * - not assigned, no choice (or "replace_first" on a task without assignee):
 *   409 {"error", "code": "assignment_choice_required", "options": ["self", "replace_first"] | ["self"]};
 * - "self": the current developer is appended to the assignees; "replace_first": the FIRST assignee
 *   is replaced by the current developer (same position), the others are kept;
 * - 200 the task JSON: blocked false, status unchanged (the status before the blocking), the open
 *   blockage closed (unblockedAt: UNBLOCKED_AT, unblockedBy: me) in the detail and the history,
 *   actions recomputed.
 */

type Json = Record<string, unknown>

export const BLOCKED_AT = '2026-10-10T08:00:00.000+00:00'
export const UNBLOCKED_AT = '2026-10-11T08:00:00.000+00:00'

export interface FakeBlockingBackend {
  blockRefusals: Record<number, { status: number; error: string; code?: string }>
  unblockRefusals: Record<number, { status: number; error: string; code?: string; options?: string[] }>
}

const DETAIL_ONLY_KEYS = ['approvals', 'comments', 'attachments', 'blockages', 'actions']

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function taskView(detail: Json): Json {
  return Object.fromEntries(Object.entries(detail).filter(([key]) => !DETAIL_ONLY_KEYS.includes(key)))
}

/** The actions of GET /api/tasks/{id} that depend on the blocking (App\Service\Task\TaskActions). */
export function blockingActions(status: string, blocked: boolean, inActiveSprint: boolean): Json {
  return {
    statusTargets: statusTargetsOf(status, blocked, inActiveSprint),
    assign: !blocked,
    block: !blocked && inActiveSprint && status !== 'done',
    unblock: blocked,
  }
}

export function installBlockingBackend(
  tasks: FakeTaskBackend,
  overrides: Partial<FakeBlockingBackend> = {},
): { backend: FakeBlockingBackend; calls: RecordedCall[] } {
  const backend: FakeBlockingBackend = { blockRefusals: {}, unblockRefusals: {}, ...overrides }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined
  let nextBlockageId = 900

  function historyOf(id: number): Json {
    tasks.histories[id] ??= emptyHistory(id)
    return tasks.histories[id]
  }

  function recompute(id: number, detail: Json): void {
    detail.actions = {
      ...(detail.actions as Json),
      ...blockingActions(detail.status as string, detail.blocked === true, tasks.activeSprintTaskIds.includes(id)),
    }
    detail.updatedAt = '2026-10-09T08:00:00.000+00:00'
  }

  function block(id: number, body: unknown): Response {
    const detail = tasks.details[id]
    if (detail === undefined) {
      return jsonResponse(404, { error: 'Task not found.' })
    }
    const refusal = backend.blockRefusals[id]
    if (refusal !== undefined) {
      return jsonResponse(refusal.status, { error: refusal.error, code: refusal.code })
    }
    const comment = (body as { comment?: unknown } | undefined)?.comment
    if (typeof comment !== 'string' || comment.trim() === '') {
      return jsonResponse(422, { error: 'A comment is required to block a task.' })
    }
    const title = String(detail.title)
    if (detail.status === 'done') {
      return jsonResponse(409, { error: `Task "${title}" is done: it cannot be blocked.` })
    }
    if (!tasks.activeSprintTaskIds.includes(id)) {
      return jsonResponse(409, { error: `Task "${title}" is not in an active sprint: it cannot be blocked.` })
    }
    if (detail.blocked === true) {
      return jsonResponse(409, { error: `Task "${title}" is already blocked.` })
    }
    const blockage = {
      id: nextBlockageId++,
      comment: comment.trim(),
      blockedAt: BLOCKED_AT,
      blockedBy: { ...tasks.me },
      unblockedAt: null,
      unblockedBy: null,
    }
    detail.blocked = true
    detail.readyForWork = false
    detail.blockages = [...((detail.blockages as unknown[]) ?? []), blockage]
    const history = historyOf(id)
    history.blockages = [...((history.blockages as unknown[]) ?? []), { ...blockage }]
    recompute(id, detail)
    return jsonResponse(200, taskView(detail))
  }

  function unblock(id: number, body: unknown): Response {
    const detail = tasks.details[id]
    if (detail === undefined) {
      return jsonResponse(404, { error: 'Task not found.' })
    }
    const refusal = backend.unblockRefusals[id]
    if (refusal !== undefined) {
      const { status, ...payload } = refusal
      return jsonResponse(status, payload)
    }
    const assignment = (body as { assignment?: unknown } | undefined)?.assignment ?? null
    if (assignment !== null && assignment !== 'self' && assignment !== 'replace_first') {
      return jsonResponse(422, { error: '"assignment" must be null, "self" or "replace_first".' })
    }
    const title = String(detail.title)
    if (detail.blocked !== true) {
      return jsonResponse(409, { error: `Task "${title}" is not blocked.`, code: 'task_not_blocked' })
    }
    const assignees = detail.assignees as Array<{ id: number }>
    if (!assignees.some((assignee) => assignee.id === tasks.me.id)) {
      if (assignment === null || (assignment === 'replace_first' && assignees.length === 0)) {
        return jsonResponse(409, {
          error: `You are not assigned to task "${title}": choose to assign yourself or to replace the first assignee.`,
          code: 'assignment_choice_required',
          options: assignees.length > 0 ? ['self', 'replace_first'] : ['self'],
        })
      }
      detail.assignees =
        assignment === 'replace_first' ? [{ ...tasks.me }, ...assignees.slice(1)] : [...assignees, { ...tasks.me }]
    }
    const close = (blockages: unknown): unknown[] =>
      ((blockages as Json[]) ?? []).map((blockage) =>
        blockage.unblockedAt === null ? { ...blockage, unblockedAt: UNBLOCKED_AT, unblockedBy: { ...tasks.me } } : blockage,
      )
    detail.blocked = false
    detail.blockages = close(detail.blockages)
    const history = historyOf(id)
    history.blockages = close(history.blockages)
    recompute(id, detail)
    return jsonResponse(200, taskView(detail))
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      const match = /^\/api\/tasks\/(\d+)\/(block|unblock)$/.exec(path)
      if (match === null || method !== 'POST') {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })
      return match[2] === 'block' ? block(Number(match[1]), body) : unblock(Number(match[1]), body)
    }),
  )

  return { backend, calls }
}
