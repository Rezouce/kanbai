import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/http'
import { moveBacklogTask } from '../../api/backlog'
import { fetchTaskDetail, updateTaskStatus } from '../../api/tasks'
import {
  addTaskToActiveSprint,
  closeSprint,
  prepareSprint,
  SprintStartError,
  startSprint,
  validateSprintClosing,
  validateSprintStart,
} from '../../api/sprints'
import { apiErrorLabel } from './frenchDisplay'

/**
 * TASK 188: the refusals of the server are shown in French, from a machine code.
 *
 * - `ApiError` (src/api/http.ts) extends Error: message = the API {"error"} (or the generic
 *   message), `status` = the HTTP status, `code` = the API `code`, else its `violation` (POST
 *   /api/teams/{id}/active-sprint/tasks), else null. The API functions used by the backlog, the
 *   sprint start / closing and the Kanban throw it on a non-2xx response; SprintStartError is an
 *   ApiError.
 * - `apiErrorLabel(error, fallback, taskTitle?)` (frenchDisplay.ts): the French label of the code
 *   of the error when it is known (the task title, when given, is quoted « like this »); otherwise
 *   the message of the error (server message as fallback); `fallback` when it is not an Error.
 */

const LOCKED = 'Task "Login" is in an active sprint: it is locked until the sprint is closed.'

function mockFetch(status: number, body: unknown): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })),
  )
}

async function rejectionOf(call: () => Promise<unknown>): Promise<unknown> {
  return call().then(
    () => {
      throw new Error('expected a rejection')
    },
    (e: unknown) => e,
  )
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('apiErrorLabel (TASK 188)', () => {
  it('translates a known code, with the task title when given', () => {
    const error = new ApiError(LOCKED, 409, 'task_locked_in_active_sprint')

    expect(apiErrorLabel(error, 'Le déplacement a échoué.', 'Login')).toBe(
      'La tâche « Login » est dans un sprint actif : elle est verrouillée jusqu\'à la clôture du sprint.',
    )
    expect(apiErrorLabel(error, 'Le déplacement a échoué.')).toBe(
      'La tâche est dans un sprint actif : elle est verrouillée jusqu\'à la clôture du sprint.',
    )
  })

  it.each([
    ['already_in_sprint', 'La tâche « T » est déjà dans le sprint actif.'],
    ['blocked', 'La tâche « T » est bloquée : elle ne peut pas être ajoutée au sprint.'],
    ['not_ready_for_work', 'La tâche « T » n\'est pas prête pour le travail.'],
    ['missing_required_story_points', 'La tâche « T » doit avoir des story points pour entrer dans un sprint.'],
    ['no_active_sprint', 'L\'équipe n\'a pas de sprint actif.'],
    ['team_has_active_sprint', 'L\'équipe a déjà un sprint actif : clôturez-le d\'abord.'],
    ['task_blocked', 'La tâche « T » est bloquée : son statut ne peut pas changer avant son déblocage.'],
    ['invalid_status_transition', 'La tâche « T » ne peut pas passer à ce statut.'],
    ['status_transition_outside_active_sprint', 'La tâche « T » n\'est pas dans un sprint actif : son statut ne peut pas changer.'],
    ['reopening_outside_active_sprint', 'La tâche « T » est terminée et n\'est pas dans un sprint actif : elle ne peut pas être rouverte.'],
    ['task_archived', 'La tâche « T » est archivée : elle est en lecture seule.'],
    ['task_not_found', 'La tâche « T » n\'existe plus.'],
    ['sprint_closing_refused', 'Le sprint ne peut pas être clôturé : certaines saisies sont invalides.'],
  ])('translates %s', (code, label) => {
    expect(apiErrorLabel(new ApiError('English message', 409, code), 'fallback', 'T')).toBe(label)
  })

  it('falls back to the message of the server for an unknown code or no code', () => {
    expect(apiErrorLabel(new ApiError('Server says no.', 409, 'some_future_code'), 'fallback')).toBe('Server says no.')
    expect(apiErrorLabel(new ApiError('Server says no.', 422, null), 'fallback')).toBe('Server says no.')
    expect(apiErrorLabel(new Error('Network down'), 'fallback')).toBe('Network down')
  })

  it('uses the fallback when the rejection is not an Error', () => {
    expect(apiErrorLabel('boom', 'Le changement de statut a échoué.')).toBe('Le changement de statut a échoué.')
    expect(apiErrorLabel(undefined, 'Le changement de statut a échoué.')).toBe('Le changement de statut a échoué.')
  })

  it('never shows an English message when the code is known', () => {
    const label = apiErrorLabel(new ApiError(LOCKED, 409, 'task_locked_in_active_sprint'), 'fallback', 'Login')
    expect(label).not.toContain('active sprint')
  })
})

describe('API errors carry the HTTP status and the machine code (TASK 188)', () => {
  it('moveBacklogTask', async () => {
    mockFetch(409, { error: LOCKED, code: 'task_locked_in_active_sprint' })
    const error = await rejectionOf(() => moveBacklogTask(7, { position: 'top' }))

    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).message).toBe(LOCKED)
    expect((error as ApiError).status).toBe(409)
    expect((error as ApiError).code).toBe('task_locked_in_active_sprint')
  })

  it('addTaskToActiveSprint: the violation is the code', async () => {
    mockFetch(422, { error: 'Task 7 is blocked: it cannot be added to the sprint.', violation: 'blocked' })
    const error = await rejectionOf(() => addTaskToActiveSprint(1, 7))

    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).code).toBe('blocked')
    expect((error as ApiError).status).toBe(422)
  })

  it('updateTaskStatus and fetchTaskDetail', async () => {
    mockFetch(409, { error: 'Task "X" is blocked: its status cannot change until it is unblocked.', code: 'task_blocked' })
    const statusError = await rejectionOf(() => updateTaskStatus(7, 'done'))
    expect(statusError).toBeInstanceOf(ApiError)
    expect((statusError as ApiError).code).toBe('task_blocked')

    mockFetch(404, { error: 'Task #7 not found.', code: 'task_not_found' })
    const detailError = await rejectionOf(() => fetchTaskDetail(7))
    expect(detailError).toBeInstanceOf(ApiError)
    expect((detailError as ApiError).code).toBe('task_not_found')
    expect((detailError as ApiError).status).toBe(404)
  })

  it('the sprint start chain', async () => {
    const body = { error: 'Team "Alpha" already has an active sprint: close it first.', code: 'team_has_active_sprint' }

    mockFetch(409, body)
    const preparation = await rejectionOf(() => prepareSprint(1, 7, {}))
    expect((preparation as ApiError).code).toBe('team_has_active_sprint')

    mockFetch(409, body)
    const validation = await rejectionOf(() => validateSprintStart(1, { 7: 3 }))
    expect((validation as ApiError).code).toBe('team_has_active_sprint')

    mockFetch(409, body)
    const start = await rejectionOf(() => startSprint(1, { 7: 3 }))
    expect(start).toBeInstanceOf(SprintStartError)
    expect(start).toBeInstanceOf(ApiError)
    expect((start as ApiError).code).toBe('team_has_active_sprint')
  })

  it('the sprint closing', async () => {
    mockFetch(409, { error: 'Team "Alpha" has no active sprint.', code: 'no_active_sprint' })
    const validation = await rejectionOf(() => validateSprintClosing(1, []))
    expect((validation as ApiError).code).toBe('no_active_sprint')

    mockFetch(422, { error: 'The sprint cannot be closed: some entries are invalid.', code: 'sprint_closing_refused' })
    const closing = await rejectionOf(() => closeSprint(1, []))
    expect(closing).toBeInstanceOf(ApiError)
    expect((closing as ApiError).code).toBe('sprint_closing_refused')
  })

  it('a body without JSON keeps the generic message and no code', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('oops', { status: 500 })))
    const error = await rejectionOf(() => moveBacklogTask(7, { position: 'top' }))

    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).code).toBeNull()
    expect((error as ApiError).status).toBe(500)
    expect((error as ApiError).message).not.toBe('')
  })
})
