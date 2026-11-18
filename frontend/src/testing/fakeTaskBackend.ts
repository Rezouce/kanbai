import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'

/**
 * Fake task detail API (TASK 070 / 056 contract, see tests/Functional/TaskDetail/TaskDetailApiTest.php
 * and TaskHistoryApiTest.php), installed on top of the current global fetch (install the account
 * backend first when the whole app is mounted): requests under /api/tasks are answered here, any
 * other request is passed to the previous fetch.
 *
 * - GET /api/tasks/{id}         -> 200 the detail JSON | 404 {"error": "Task not found."};
 * - GET /api/tasks/{id}/history -> 200 the history JSON | 404 {"error": "Task not found."};
 * - POST /api/tasks/{id}/assignees/me (TASK 033) -> 200 the task JSON (the detail without its
 *   detail-only keys: approvals, comments, attachments, blockages, actions) with the current
 *   developer (`me`, Bob id 1 like GET /api/me of fakeAccountBackend) appended to the assignees,
 *   idempotent | 404 unknown task | the refusal of `assignmentRefusals[id]`, nothing changed;
 * - DELETE /api/tasks/{id}/assignees/{developerId} -> 200 the task JSON without that assignee
 *   (no-op when not assigned) | 404 unknown task | the refusal of `assignmentRefusals[id]`;
 * - DELETE /api/tasks/{id} (TASK 034, optional body {"comment"}) -> 404 unknown task | the refusal
 *   of `deletionRefusals[id]` (e.g. 409 Done task or task in an active sprint), nothing changed |
 *   when the detail `actions.delete` is "archive" (TASK 175: the outcome of
 *   App\Domain\Task\TaskDeletionRule exposed by the detail, i.e. the task took part in a sprint):
 *   ARCHIVING, the comment is mandatory (missing or blank -> 422 {"error"}), then 204 and the
 *   history gets `archive` {archivedAt, archivedBy: me, comment} and the detail `actions.delete`
 *   false | otherwise PHYSICAL deletion: 204, the detail and the history are removed (GET -> 404);
 * - PUT /api/tasks/{id}/status {"status"} (TASK 040 / 097) -> 404 unknown task | 422 invalid status |
 *   the refusal of `statusRefusals[id]` | 409 {"error"} blocked task, transition not allowed (same
 *   status included), Done task reopened outside an active sprint (`activeSprintTaskIds`) or any
 *   other change of a task outside an active sprint (TASK 119, aligned in TASK 175) |
 *   200 the task JSON: status changed IN PLACE, the current developer assigned when the task goes
 *   from todo to in_progress without assignee, and the detail `actions.statusTargets` recomputed;
 * - POST /api/tasks/{id}/approval (TASK 038 / 095) -> 404 unknown task | the refusal of
 *   `approvalRefusals[id]` | 409 {"error"} the current developer is the creator, nothing recorded |
 *   200 the task JSON (no detail-only key), idempotent: `me` appended to the detail `approvals`,
 *   `approvalCount` = number of approvals (deactivated approvers included), `readyForWork`
 *   recomputed (not blocked and approvalCount >= requiredApprovals), `actions.approve` false and
 *   `actions.withdrawApproval` true, all IN PLACE;
 * - DELETE /api/tasks/{id}/approval -> 404 | `approvalRefusals[id]` | 200 the task JSON, `me`
 *   removed from the approvals (no-op when absent), count / readyForWork / actions recomputed the
 *   other way round (approve true unless `me` is the creator);
 * - PATCH /api/tasks/{id} (TASK 027 / 028 / 031, used by TASK 110) {title?, description?, dod?,
 *   storyPoints?}, only the given keys -> 404 unknown task | the refusal of `editRefusals[id]`,
 *   nothing changed | 422 {"error"} blank or too long title (> 255), story points not a number >= 0 |
 *   only ACTUAL changes count (title compared after trim, documents by JSON, story points by value);
 *   no actual change -> 200, nothing changed | 409 {"error", "code": "task_version_conflict"} a
 *   `version` key different from the stored version (TASK 136 / 153), nothing changed | 409 {"error"}
 *   task in the active sprint (`activeSprintTaskIds`, TaskLockedInActiveSprintException), nothing
 *   changed | otherwise 200 the task JSON, the changes applied IN PLACE, `version` incremented and,
 *   when the task WAS Ready for work, its approvals
 *   reset (TASK 031: approvals emptied, approvalCount 0, readyForWork recomputed, actions.approve
 *   true unless `me` is the creator, actions.withdrawApproval false). A blocked task is NOT refused
 *   here, like the real API (TaskActions: edit = not archived and not in an active sprint);
 *   TASK 148: `projectId` (an id of `projects`, else 422 {"error"} unknown; archived -> 422) and
 *   `typeId` (a type of `teamTaskTypes[team.id]`, else 422 {"error"} not associated) move the task;
 *   they are actual changes when they differ from the current ones, keep the approvals (no reset)
 *   and a type change takes the `requiredApprovals` of the new team/type couple, `readyForWork`
 *   recomputed (not blocked and approvalCount >= requiredApprovals);
 * - GET /api/projects?q= (only when `projects` is given) -> 200 the projects whose name contains q
 *   (case-insensitive), archived ones included with `archived: true`, like the real API;
 * - GET /api/teams/{id}/task-types (only when `teamTaskTypes` is given) -> 200 `teamTaskTypes[id]`
 *   (empty list for an unknown team);
 * - anything else under /api/tasks -> 404 {"error": "Not found."}.
 */

type Json = Record<string, unknown>

export interface FakeTaskBackend {
  /** Detail JSON (GET /api/tasks/{id}) by task id. */
  details: Record<number, Json>
  /** History JSON (GET /api/tasks/{id}/history) by task id; a default empty history otherwise. */
  histories: Record<number, Json>
  /** The logged-in developer, assigned by POST .../assignees/me. */
  me: Json
  /** Business refusal of the assignee changes of a task (e.g. 409 blocked task, 403 deactivated actor). */
  assignmentRefusals: Record<number, { status: number; error: string; code?: string }>
  /** Business refusal of DELETE /api/tasks/{id} (e.g. 409 Done task, 409 task in an active sprint). */
  deletionRefusals: Record<number, { status: number; error: string }>
  /**
   * Refusal of PUT /api/tasks/{id}/status returned instead of applying the rules (e.g. the task was
   * blocked by somebody else after the page was loaded: the displayed targets are stale).
   */
  statusRefusals: Record<number, { status: number; error: string; code?: string }>
  /** Ids of the tasks in the active sprint of their team (a Done task can only be reopened there). */
  activeSprintTaskIds: number[]
  /** Business refusal of POST / DELETE /api/tasks/{id}/approval (e.g. 409 archived task). */
  approvalRefusals: Record<number, { status: number; error: string; code?: string }>
  /** Business refusal of PATCH /api/tasks/{id} (e.g. 409 archived task). */
  editRefusals: Record<number, { status: number; error: string }>
  /** TASK 148: existing projects ({id, name, archived}); also served by GET /api/projects?q= when given. */
  projects?: Json[]
  /**
   * TASK 148: types associated with each team ({taskType: {id, name}, requiredApprovals,
   * storyPointsRequired}) by team id; also served by GET /api/teams/{id}/task-types when given.
   */
  teamTaskTypes?: Record<number, Json[]>
}

/** Message of the 409 refusal of POST /api/tasks/{id}/approval by the creator (CreatorCannotApproveException). */
export const creatorCannotApproveMessage = (taskId: number): string => `The creator of task #${taskId} cannot approve it.`

/** Allowed status transitions (App\Domain\Task\TaskStatusTransition, TASK 040). */
export const STATUS_TRANSITIONS: Record<string, string[]> = {
  todo: ['in_progress'],
  in_progress: ['todo', 'done'],
  done: ['in_progress', 'todo'],
}

/** Messages of the 409 refusals of PUT /api/tasks/{id}/status (the backend exceptions). */
export const statusRefusalMessages = {
  blocked: (title: string) => `Task "${title}" is blocked: its status cannot change until it is unblocked.`,
  invalid: (title: string, from: string, to: string) => `Task "${title}" cannot move from ${from} to ${to}.`,
  reopening: (title: string) => `Task "${title}" is done and not in an active sprint: it cannot be reopened.`,
  outsideActiveSprint: (title: string) => `Task "${title}" is not in an active sprint: its status cannot change.`,
}

/** Messages of the refusals of PATCH /api/tasks/{id} (the backend exceptions). */
export const editRefusalMessages = {
  activeSprint: (title: string) => `Task "${title}" is in an active sprint: it is locked until the sprint is closed.`,
  archived: (title: string) => `Task "${title}" is archived: it cannot be edited.`,
  blankTitle: 'The title of a task cannot be blank.',
  tooLongTitle: 'The title of a task cannot be longer than 255 characters.',
  storyPoints: (given: unknown) => `Story points must be a number >= 0, ${String(given)} given.`,
  unknownProject: (id: unknown) => `Project ${String(id)} not found.`,
  archivedProject: (name: string) => `Project "${name}" is archived: reactivate it to put tasks in it.`,
  typeNotAssociated: (type: string, team: string) => `Task type "${type}" is not associated with team "${team}".`,
  versionConflict: (title: string, expected: unknown, current: unknown) =>
    `Task "${title}" was modified since you read it (version ${String(expected)}, current version ${String(current)}): reload it and retry.`,
}

/**
 * actions.statusTargets of GET /api/tasks/{id} (App\Service\Task\TaskActions with
 * TaskStatusTransition::targetsFrom()): none for a blocked task, none outside an active sprint
 * whatever the status (TASK 119, fake aligned in TASK 175), the allowed transitions otherwise.
 */
export function statusTargetsOf(status: string, blocked: boolean, inActiveSprint: boolean): string[] {
  if (blocked || !inActiveSprint) {
    return []
  }
  return [...STATUS_TRANSITIONS[status]]
}

/** Date of the archiving done by the fake DELETE /api/tasks/{id}. */
export const ARCHIVED_AT = '2026-10-09T08:00:00.000+00:00'

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

const doc = (text: string): Json => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

export const ALICE = { id: 1, name: 'Alice', avatar: null }
export const CAROL = { id: 3, name: 'Carol', avatar: null }
/** The developer logged in by fakeAccountBackend (GET /api/me: id 1, "Bob"). */
export const ME = { id: 1, name: 'Bob', avatar: null }

const DETAIL_ONLY_KEYS = ['approvals', 'comments', 'attachments', 'blockages', 'actions']

/** The task JSON (TaskView) of a detail JSON, as returned by the assignment routes. */
function taskView(detail: Json): Json {
  return Object.fromEntries(Object.entries(detail).filter(([key]) => !DETAIL_ONLY_KEYS.includes(key)))
}

/** Actions of GET /api/tasks/{id} with every action unavailable, then the overrides. */
export function noActions(overrides: Json = {}): Json {
  return {
    edit: false,
    statusTargets: [],
    assign: false,
    approve: false,
    withdrawApproval: false,
    block: false,
    unblock: false,
    changeTeam: false,
    delete: false,
    attachments: false,
    ...overrides,
  }
}

/** A complete detail JSON (GET /api/tasks/{id}) for task `id`, then the overrides. */
export function taskDetail(id: number, overrides: Json = {}): Json {
  return {
    id,
    title: `Task ${id}`,
    description: doc(`Description of task ${id}`),
    dod: doc(`DoD of task ${id}`),
    project: { id: 30, name: 'Kanbai project' },
    team: { id: 1, name: 'Équipe Alpha' },
    type: { id: 50, name: 'Feature' },
    storyPoints: 3,
    version: 1,
    status: 'todo',
    backlogPosition: 0,
    blocked: false,
    readyForWork: false,
    approvalCount: 0,
    requiredApprovals: 2,
    creator: ALICE,
    assignees: [],
    createdAt: '2026-10-01T08:00:00.000+00:00',
    updatedAt: '2026-10-02T08:00:00.000+00:00',
    approvals: [],
    comments: [],
    attachments: [],
    blockages: [],
    actions: noActions(),
    ...overrides,
  }
}

/** An empty history JSON (GET /api/tasks/{id}/history) for task `id`. */
export function emptyHistory(id: number): Json {
  return { task: { id, title: `Task ${id}` }, archive: null, sprints: [], blockages: [] }
}

/**
 * Installs the fake task API on top of the current global fetch. Returns the backend state and the
 * task calls only.
 */
export function installTaskBackend(overrides: Partial<FakeTaskBackend> = {}): {
  backend: FakeTaskBackend
  calls: RecordedCall[]
} {
  const backend: FakeTaskBackend = {
    details: {},
    histories: {},
    me: ME,
    assignmentRefusals: {},
    deletionRefusals: {},
    statusRefusals: {},
    activeSprintTaskIds: [],
    approvalRefusals: {},
    editRefusals: {},
    ...overrides,
  }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch | undefined

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const isGet = (init?.method ?? 'GET').toUpperCase() === 'GET'
      if (isGet && path === '/api/projects' && backend.projects !== undefined) {
        calls.push({ method: 'GET', url, body: undefined })
        const q = (new URLSearchParams(url.split('?')[1] ?? '').get('q') ?? '').trim().toLowerCase()
        return jsonResponse(200, backend.projects.filter((project) => String(project.name).toLowerCase().includes(q)))
      }
      const teamTypes = /^\/api\/teams\/(\d+)\/task-types$/.exec(path)
      if (isGet && teamTypes !== null && backend.teamTaskTypes !== undefined) {
        calls.push({ method: 'GET', url, body: undefined })
        return jsonResponse(200, backend.teamTaskTypes[Number(teamTypes[1])] ?? [])
      }
      if (path !== '/api/tasks' && !path.startsWith('/api/tasks/')) {
        if (previous === undefined) {
          return jsonResponse(404, { error: 'Not found.' })
        }
        return previous(input, init)
      }
      const method = (init?.method ?? 'GET').toUpperCase()
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : undefined
      calls.push({ method, url, body })

      const assignment = /^\/api\/tasks\/(\d+)\/assignees\/(me|\d+)$/.exec(path)
      if (assignment !== null && ((method === 'POST' && assignment[2] === 'me') || (method === 'DELETE' && assignment[2] !== 'me'))) {
        const id = Number(assignment[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const refusal = backend.assignmentRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error, code: refusal.code })
        }
        const assignees = detail.assignees as Array<{ id: number }>
        if (method === 'POST') {
          if (!assignees.some((assignee) => assignee.id === backend.me.id)) {
            detail.assignees = [...assignees, { ...backend.me }]
          }
        } else {
          detail.assignees = assignees.filter((assignee) => assignee.id !== Number(assignment[2]))
        }
        detail.updatedAt = '2026-10-09T08:00:00.000+00:00'
        return jsonResponse(200, taskView(detail))
      }

      const approval = /^\/api\/tasks\/(\d+)\/approval$/.exec(path)
      if (approval !== null && (method === 'POST' || method === 'DELETE')) {
        const id = Number(approval[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const refusal = backend.approvalRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error, code: refusal.code })
        }
        const isCreator = (detail.creator as { id: number }).id === backend.me.id
        if (method === 'POST' && isCreator) {
          return jsonResponse(409, { error: creatorCannotApproveMessage(id) })
        }
        const approvals = detail.approvals as Array<{ id: number }>
        if (method === 'POST') {
          if (!approvals.some((approver) => approver.id === backend.me.id)) {
            detail.approvals = [...approvals, { ...backend.me }]
          }
        } else {
          detail.approvals = approvals.filter((approver) => approver.id !== backend.me.id)
        }
        const count = (detail.approvals as unknown[]).length
        const required = detail.requiredApprovals as number | null
        detail.approvalCount = count
        detail.readyForWork = detail.blocked !== true && required !== null && count >= required
        detail.actions = {
          ...(detail.actions as Json),
          approve: method === 'DELETE' && !isCreator,
          withdrawApproval: method === 'POST',
        }
        detail.updatedAt = '2026-10-09T08:00:00.000+00:00'
        return jsonResponse(200, taskView(detail))
      }

      const statusChange = /^\/api\/tasks\/(\d+)\/status$/.exec(path)
      if (statusChange !== null && method === 'PUT') {
        const id = Number(statusChange[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const target = (body as { status?: unknown } | undefined)?.status
        if (target !== 'todo' && target !== 'in_progress' && target !== 'done') {
          return jsonResponse(422, { error: '"status" must be "todo", "in_progress" or "done".' })
        }
        const refusal = backend.statusRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error, code: refusal.code })
        }
        const title = detail.title as string
        const from = detail.status as string
        if (detail.blocked === true) {
          return jsonResponse(409, { error: statusRefusalMessages.blocked(title) })
        }
        if (!STATUS_TRANSITIONS[from].includes(target)) {
          return jsonResponse(409, { error: statusRefusalMessages.invalid(title, from, target) })
        }
        const inActiveSprint = backend.activeSprintTaskIds.includes(id)
        if (from === 'done' && !inActiveSprint) {
          return jsonResponse(409, { error: statusRefusalMessages.reopening(title) })
        }
        if (!inActiveSprint) {
          return jsonResponse(409, { error: statusRefusalMessages.outsideActiveSprint(title) })
        }
        // Mutated in place: a Kanban fake sharing this object sees the new state.
        detail.status = target
        if (from === 'todo' && target === 'in_progress' && (detail.assignees as unknown[]).length === 0) {
          detail.assignees = [{ ...backend.me }]
        }
        detail.updatedAt = '2026-10-09T08:00:00.000+00:00'
        detail.actions = { ...(detail.actions as Json), statusTargets: statusTargetsOf(target, false, inActiveSprint) }
        return jsonResponse(200, taskView(detail))
      }

      const edition = /^\/api\/tasks\/(\d+)$/.exec(path)
      if (edition !== null && method === 'PATCH') {
        const id = Number(edition[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const refusal = backend.editRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error })
        }
        const patch = (body ?? {}) as Json
        const has = (key: string): boolean => Object.prototype.hasOwnProperty.call(patch, key)
        let title: string | null = null
        if (has('title') && patch.title !== null) {
          title = String(patch.title).trim()
          if (title === '') {
            return jsonResponse(422, { error: editRefusalMessages.blankTitle })
          }
          if (title.length > 255) {
            return jsonResponse(422, { error: editRefusalMessages.tooLongTitle })
          }
        }
        const points = patch.storyPoints
        if (has('storyPoints') && points !== null && (typeof points !== 'number' || !Number.isFinite(points) || points < 0)) {
          return jsonResponse(422, { error: editRefusalMessages.storyPoints(points) })
        }
        const changes: Json = {}
        if (title !== null && title !== detail.title) {
          changes.title = title
        }
        for (const key of ['description', 'dod', 'storyPoints']) {
          if (has(key) && JSON.stringify(patch[key] ?? null) !== JSON.stringify(detail[key] ?? null)) {
            changes[key] = patch[key] ?? null
          }
        }
        const contentChanged = Object.keys(changes).length > 0
        const currentProject = detail.project as { id: number }
        if (has('projectId') && patch.projectId !== null && patch.projectId !== currentProject.id) {
          const project = (backend.projects ?? []).find((candidate) => candidate.id === patch.projectId)
          if (project === undefined) {
            return jsonResponse(422, { error: editRefusalMessages.unknownProject(patch.projectId) })
          }
          if (project.archived === true) {
            return jsonResponse(422, { error: editRefusalMessages.archivedProject(String(project.name)) })
          }
          changes.project = { id: project.id, name: project.name }
        }
        let newRequiredApprovals: number | null = null
        const currentType = detail.type as { id: number }
        if (has('typeId') && patch.typeId !== null && patch.typeId !== currentType.id) {
          const team = detail.team as { id: number; name: string }
          const entry = (backend.teamTaskTypes?.[team.id] ?? []).find((candidate) => (candidate.taskType as { id: number }).id === patch.typeId)
          if (entry === undefined) {
            return jsonResponse(422, { error: editRefusalMessages.typeNotAssociated(`#${String(patch.typeId)}`, team.name) })
          }
          const type = entry.taskType as { id: number; name: string }
          changes.type = { id: type.id, name: type.name }
          newRequiredApprovals = entry.requiredApprovals as number
        }
        if (Object.keys(changes).length === 0) {
          return jsonResponse(200, taskView(detail))
        }
        if (has('version') && patch.version !== (detail.version ?? 1)) {
          return jsonResponse(409, {
            error: editRefusalMessages.versionConflict(detail.title as string, patch.version, detail.version ?? 1),
            code: 'task_version_conflict',
          })
        }
        if (backend.activeSprintTaskIds.includes(id)) {
          return jsonResponse(409, { error: editRefusalMessages.activeSprint(detail.title as string) })
        }
        const wasReady = detail.readyForWork === true
        // Mutated in place: a later GET (reload of the page) returns the persisted values.
        Object.assign(detail, changes)
        detail.version = ((detail.version as number | undefined) ?? 1) + 1
        if (newRequiredApprovals !== null) {
          // TASK 031 / 148: a type change keeps the approvals and re-evaluates readiness.
          detail.requiredApprovals = newRequiredApprovals
          detail.readyForWork = detail.blocked !== true && (detail.approvalCount as number) >= newRequiredApprovals
        }
        if (contentChanged && wasReady && (detail.approvals as unknown[]).length > 0) {
          const isCreator = (detail.creator as { id: number }).id === backend.me.id
          const required = detail.requiredApprovals as number | null
          detail.approvals = []
          detail.approvalCount = 0
          detail.readyForWork = detail.blocked !== true && required !== null && required <= 0
          detail.actions = { ...(detail.actions as Json), approve: !isCreator, withdrawApproval: false }
        }
        detail.updatedAt = '2026-10-09T08:00:00.000+00:00'
        return jsonResponse(200, taskView(detail))
      }

      const deletion = /^\/api\/tasks\/(\d+)$/.exec(path)
      if (deletion !== null && method === 'DELETE') {
        const id = Number(deletion[1])
        const detail = backend.details[id]
        if (detail === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const refusal = backend.deletionRefusals[id]
        if (refusal !== undefined) {
          return jsonResponse(refusal.status, { error: refusal.error })
        }
        const history = backend.histories[id] ?? emptyHistory(id)
        if ((detail.actions as Json | undefined)?.delete === 'archive') {
          const comment = (body as { comment?: unknown } | undefined)?.comment
          if (typeof comment !== 'string' || comment.trim() === '') {
            return jsonResponse(422, { error: 'A comment is required to archive a task that took part in a sprint.' })
          }
          backend.histories[id] = { ...history, archive: { archivedAt: ARCHIVED_AT, archivedBy: { ...backend.me }, comment } }
          detail.actions = { ...(detail.actions as Json), delete: false, edit: false, changeTeam: false, attachments: false }
          return jsonResponse(204)
        }
        delete backend.details[id]
        delete backend.histories[id]
        return jsonResponse(204)
      }

      const match = /^\/api\/tasks\/(\d+)(\/history)?$/.exec(path)
      if (method !== 'GET' || match === null) {
        return jsonResponse(404, { error: 'Not found.' })
      }
      const id = Number(match[1])
      const detail = backend.details[id]
      if (detail === undefined) {
        return jsonResponse(404, { error: 'Task not found.' })
      }

      return jsonResponse(200, match[2] ? (backend.histories[id] ?? emptyHistory(id)) : detail)
    }),
  )

  return { backend, calls }
}
