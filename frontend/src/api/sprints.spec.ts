import { afterEach, describe, expect, it, vi } from 'vitest'
import { fetchSprintCapacityHistory, fetchSprintTeamOptions, prepareSprint, selectSprintTasks, startSprint, validateSprintStart, addTaskToActiveSprint, fetchSprintClosing, validateSprintClosing, fetchSprintClosingComments, closeSprint } from './sprints'

/**
 * TASK 044 (client side of the sprint team choice, frontend/src/api/sprints.ts, to be created).
 *
 * fetchSprintTeamOptions(): GET /api/sprints/team-options with Accept: application/json.
 * Resolves with the parsed list of SprintTeamOption {id, name, member, hasActiveSprint}, unchanged
 * (server order: the developer's teams first). Throws on a non-2xx response with the API message
 * ({"error"}) when there is one, else "Sprint team options load failed with HTTP <status>".
 */

function mockFetch(status: number, body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

const options = [
  { id: 4, name: 'Mine', member: true, hasActiveSprint: false },
  { id: 2, name: 'Other', member: false, hasActiveSprint: true },
]

describe('fetchSprintTeamOptions', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the team options and resolves with the list unchanged', async () => {
    const fetchMock = mockFetch(200, options)

    await expect(fetchSprintTeamOptions()).resolves.toEqual(options)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/team-options')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message on an error response', async () => {
    mockFetch(500, { error: 'Boom.' })

    await expect(fetchSprintTeamOptions()).rejects.toThrow('Boom.')
  })

  it('throws a generic message when the error response has no message', async () => {
    mockFetch(401, {})

    await expect(fetchSprintTeamOptions()).rejects.toThrow('Sprint team options load failed with HTTP 401')
  })
})

/**
 * TASK 045: selectSprintTasks(teamId, boundTaskId): POST /api/teams/{teamId}/sprint-selection
 * with {"boundTaskId"} (JSON). Resolves with the parsed body {team, items} unchanged. Throws on a
 * non-2xx response with the API message when there is one, else
 * "Sprint task selection failed with HTTP <status>".
 */
describe('selectSprintTasks', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('POSTs the bound and resolves with the selection unchanged', async () => {
    const body = { team: { id: 4, name: 'Core', archived: false }, items: [{ id: 1 }, { id: 2 }] }
    const fetchMock = mockFetch(200, body)

    await expect(selectSprintTasks(4, 2)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/sprint-selection')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({ boundTaskId: 2 })
  })

  it('throws the API message on an error response', async () => {
    mockFetch(422, { error: 'Select at least one task.' })

    await expect(selectSprintTasks(4, 2)).rejects.toThrow('Select at least one task.')
  })

  it('throws a generic message when the error response has no message', async () => {
    mockFetch(500, {})

    await expect(selectSprintTasks(4, 2)).rejects.toThrow('Sprint task selection failed with HTTP 500')
  })
})

/**
 * TASK 046: prepareSprint(teamId, boundTaskId, planned = {}): POST
 * /api/teams/{teamId}/sprint-preparation with {"boundTaskId", "planned": [{"taskId", "storyPoints"}]}
 * (JSON), planned being the values already entered (Record<taskId, number | null>, sent in
 * ascending task id order). Resolves with the parsed body {team, items, totalPlannedStoryPoints,
 * valid} unchanged. Throws on a non-2xx response with the API message when there is one, else
 * "Sprint preparation failed with HTTP <status>".
 */
describe('prepareSprint', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('POSTs the bound and the entered values and resolves with the preparation unchanged', async () => {
    const body = {
      team: { id: 4, name: 'Core', archived: false },
      items: [{ task: { id: 1 }, estimatedStoryPoints: 3, plannedStoryPoints: 2, storyPointsRequired: true, violation: null }],
      totalPlannedStoryPoints: 2,
      valid: true,
    }
    const fetchMock = mockFetch(200, body)

    await expect(prepareSprint(4, 2, { 2: null, 1: 2 })).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/sprint-preparation')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({
      boundTaskId: 2,
      planned: [
        { taskId: 1, storyPoints: 2 },
        { taskId: 2, storyPoints: null },
      ],
    })
  })

  it('sends an empty list without entered values', async () => {
    const fetchMock = mockFetch(200, { team: {}, items: [], totalPlannedStoryPoints: 0, valid: true })

    await prepareSprint(4, 2)

    expect(JSON.parse(fetchMock.mock.calls[0][1]?.body as string)).toEqual({ boundTaskId: 2, planned: [] })
  })

  it('throws the API message on an error response', async () => {
    mockFetch(409, { error: 'The team already has an active sprint.' })

    await expect(prepareSprint(4, 2, {})).rejects.toThrow('The team already has an active sprint.')
  })

  it('throws a generic message when the error response has no message', async () => {
    mockFetch(500, {})

    await expect(prepareSprint(4, 2, {})).rejects.toThrow('Sprint preparation failed with HTTP 500')
  })
})

/**
 * TASK 047: fetchSprintCapacityHistory(teamId): GET /api/teams/{teamId}/sprint-capacity-history
 * with Accept: application/json. Resolves with the parsed body {team, sprints,
 * averageDoneStoryPoints} unchanged. Throws on a non-2xx response with the API message when there
 * is one, else "Sprint capacity history load failed with HTTP <status>".
 */
describe('fetchSprintCapacityHistory', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  const history = {
    team: { id: 4, name: 'Core', archived: false },
    sprints: [
      {
        id: 9,
        number: 3,
        name: 'Sprint 3 - Core',
        startedAt: '2026-10-13T08:00:00.000+00:00',
        endedAt: '2026-10-27T08:00:00.000+00:00',
        doneStoryPoints: 12.5,
        notPlannedStoryPoints: 2,
      },
    ],
    averageDoneStoryPoints: 12.5,
  }

  it('GETs the history of the team and resolves with the body unchanged', async () => {
    const fetchMock = mockFetch(200, history)

    await expect(fetchSprintCapacityHistory(4)).resolves.toEqual(history)

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/sprint-capacity-history')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws the API message on an error response', async () => {
    mockFetch(404, { error: 'Team not found.' })

    await expect(fetchSprintCapacityHistory(4)).rejects.toThrow('Team not found.')
  })

  it('throws a generic message when the error response has no message', async () => {
    mockFetch(500, {})

    await expect(fetchSprintCapacityHistory(4)).rejects.toThrow('Sprint capacity history load failed with HTTP 500')
  })
})

/**
 * TASK 049: validateSprintStart(teamId, planned, confirmMissingStoryPoints = false): POST
 * /api/teams/{teamId}/sprint-start-validation with {"tasks": [{"taskId", "storyPoints"}]} in
 * ascending task id order, plus "confirmMissingStoryPoints": true only when confirmed. Resolves
 * with the parsed body unchanged. Throws on a non-2xx response with the API message when there
 * is one, else "Sprint start validation failed with HTTP <status>".
 */
describe('validateSprintStart', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('POSTs the selected tasks and resolves with the validation unchanged', async () => {
    const body = {
      team: { id: 4, name: 'Core', archived: false },
      items: [],
      missingStoryPoints: { warning: true, taskIds: [2], confirmed: false },
      excludedTaskIds: [],
      canStart: false,
    }
    const fetchMock = mockFetch(200, body)

    await expect(validateSprintStart(4, { 2: null, 1: 2 })).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/sprint-start-validation')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({
      tasks: [
        { taskId: 1, storyPoints: 2 },
        { taskId: 2, storyPoints: null },
      ],
    })
  })

  it('sends the confirmation', async () => {
    const fetchMock = mockFetch(200, {})

    await validateSprintStart(4, { 1: null }, true)

    expect(JSON.parse(fetchMock.mock.calls[0][1]?.body as string)).toEqual({
      tasks: [{ taskId: 1, storyPoints: null }],
      confirmMissingStoryPoints: true,
    })
  })

  it('throws with the API message or a generic one', async () => {
    mockFetch(409, { error: 'The team already has an active sprint.' })
    await expect(validateSprintStart(4, { 1: 2 })).rejects.toThrow('The team already has an active sprint.')

    mockFetch(500, null)
    await expect(validateSprintStart(4, { 1: 2 })).rejects.toThrow('Sprint start validation failed with HTTP 500')
  })
})

/**
 * TASK 050: startSprint(teamId, planned, confirmMissingStoryPoints = false): POST
 * /api/teams/{teamId}/sprints with the same body as validateSprintStart ({"tasks": [{"taskId",
 * "storyPoints"}]} in ascending task id order, plus "confirmMissingStoryPoints": true only when
 * confirmed). Resolves with the started sprint unchanged ({id, number, name, team, startedAt,
 * endedAt, taskIds}). Throws on a non-2xx response with the API message when there is one, else
 * "Sprint start failed with HTTP <status>".
 */
describe('startSprint', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('POSTs the selected tasks and resolves with the started sprint', async () => {
    const sprint = {
      id: 12,
      number: 3,
      name: 'Sprint 3 - Core',
      team: { id: 4, name: 'Core', archived: false },
      startedAt: '2026-11-04T09:15:30.123+00:00',
      endedAt: null,
      taskIds: [1, 2],
    }
    const fetchMock = mockFetch(201, sprint)

    await expect(startSprint(4, { 2: null, 1: 2 })).resolves.toEqual(sprint)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/sprints')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({
      tasks: [
        { taskId: 1, storyPoints: 2 },
        { taskId: 2, storyPoints: null },
      ],
    })
  })

  it('sends the confirmation', async () => {
    const fetchMock = mockFetch(201, {})

    await startSprint(4, { 1: null }, true)

    expect(JSON.parse(fetchMock.mock.calls[0][1]?.body as string)).toEqual({
      tasks: [{ taskId: 1, storyPoints: null }],
      confirmMissingStoryPoints: true,
    })
  })

  it('throws with the API message or a generic one', async () => {
    mockFetch(409, { error: 'The team already has an active sprint.' })
    await expect(startSprint(4, { 1: 2 })).rejects.toThrow('The team already has an active sprint.')

    mockFetch(500, null)
    await expect(startSprint(4, { 1: 2 })).rejects.toThrow('Sprint start failed with HTTP 500')
  })
})

/**
 * TASK 051: addTaskToActiveSprint(teamId, taskId): POST /api/teams/{teamId}/active-sprint/tasks
 * with {"taskId"} (JSON, Accept: application/json). Resolves with the added task unchanged
 * ({sprintId, taskId, addedAfterStart, expectedStatus, status}). Throws on a non-2xx response with
 * the API message when there is one, else "Sprint task addition failed with HTTP <status>".
 */
describe('addTaskToActiveSprint', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('POSTs the task and resolves with the added task', async () => {
    const added = { sprintId: 12, taskId: 7, addedAfterStart: true, expectedStatus: 'not_planned', status: 'todo' }
    const fetchMock = mockFetch(201, added)

    await expect(addTaskToActiveSprint(4, 7)).resolves.toEqual(added)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/active-sprint/tasks')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({ taskId: 7 })
  })

  it('throws with the API message or a generic one', async () => {
    mockFetch(422, { error: 'Task 7 is blocked.', violation: 'blocked' })
    await expect(addTaskToActiveSprint(4, 7)).rejects.toThrow('Task 7 is blocked.')

    mockFetch(500, null)
    await expect(addTaskToActiveSprint(4, 7)).rejects.toThrow('Sprint task addition failed with HTTP 500')
  })
})

/**
 * TASK 052: fetchSprintClosing(teamId): GET /api/teams/{teamId}/active-sprint/closing with
 * Accept: application/json; resolves with the parsed body unchanged ({team, sprint, items}).
 * validateSprintClosing(teamId, entries): POST /api/teams/{teamId}/active-sprint/closing-validation
 * with {"tasks": entries} (entries = [{taskId, doneStoryPoints, remainingStoryPoints}], sent as
 * given) and Content-Type/Accept application/json; resolves with the parsed body unchanged
 * ({items, canClose}). Both throw on a non-2xx response with the API message when there is one,
 * else "Sprint closing load failed with HTTP <status>" / "Sprint closing validation failed with
 * HTTP <status>".
 */
describe('fetchSprintClosing', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the closing page of the active sprint', async () => {
    const body = { team: { id: 4, name: 'Core', archived: false }, sprint: { id: 9, number: 2, name: 'Sprint 2 - Core' }, items: [] }
    const fetchMock = mockFetch(200, body)

    await expect(fetchSprintClosing(4)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/active-sprint/closing')
    expect(init?.method ?? 'GET').toBe('GET')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws with the API message or a generic one', async () => {
    mockFetch(409, { error: 'Team "Core" has no active sprint.' })
    await expect(fetchSprintClosing(4)).rejects.toThrow('Team "Core" has no active sprint.')

    mockFetch(500, null)
    await expect(fetchSprintClosing(4)).rejects.toThrow('Sprint closing load failed with HTTP 500')
  })
})

describe('validateSprintClosing', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('POSTs the entered values and resolves with the validation unchanged', async () => {
    const body = { items: [], canClose: true }
    const fetchMock = mockFetch(200, body)
    const entries = [
      { taskId: 2, doneStoryPoints: 0, remainingStoryPoints: 3 },
      { taskId: 1, doneStoryPoints: 5, remainingStoryPoints: null },
    ]

    await expect(validateSprintClosing(4, entries)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/active-sprint/closing-validation')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({ tasks: entries })
  })

  it('throws with the API message or a generic one', async () => {
    mockFetch(422, { error: 'Task 3 is not a task of the active sprint.' })
    await expect(validateSprintClosing(4, [])).rejects.toThrow('Task 3 is not a task of the active sprint.')

    mockFetch(500, null)
    await expect(validateSprintClosing(4, [])).rejects.toThrow('Sprint closing validation failed with HTTP 500')
  })
})

/**
 * TASK 053: SprintClosingEntry gains an optional "comment" (string | null), sent as given;
 * validation items gain storyPointsModified and comment.
 *
 * fetchSprintClosingComments(sprintId): GET /api/sprints/{sprintId}/closing-comments with Accept:
 * application/json; resolves with the parsed body unchanged ({sprint, items: [{taskId, comment}]});
 * throws on a non-2xx response with the API message when there is one, else
 * "Sprint closing comments load failed with HTTP <status>".
 */
describe('validateSprintClosing with comments', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends the comments as given', async () => {
    const body = {
      items: [{ task: {}, storyPointsModified: true, comment: 'Bigger', violations: [] }],
      canClose: true,
    }
    const fetchMock = mockFetch(200, body)
    const entries = [
      { taskId: 2, doneStoryPoints: 4, remainingStoryPoints: 3, comment: 'Bigger' },
      { taskId: 1, doneStoryPoints: 5, remainingStoryPoints: null, comment: null },
    ]

    await expect(validateSprintClosing(4, entries)).resolves.toEqual(body)

    const [, init] = fetchMock.mock.calls[0]
    expect(JSON.parse(init?.body as string)).toEqual({ tasks: entries })
  })
})

describe('fetchSprintClosingComments', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('GETs the closing comments of a sprint', async () => {
    const body = { sprint: { id: 7, number: 2, name: 'Sprint 2 - Core' }, items: [{ taskId: 3, comment: { id: 9 } }] }
    const fetchMock = mockFetch(200, body)

    await expect(fetchSprintClosingComments(7)).resolves.toEqual(body)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/sprints/7/closing-comments')
    expect(init?.headers).toMatchObject({ Accept: 'application/json' })
  })

  it('throws with the API message or a generic one', async () => {
    mockFetch(404, { error: 'Sprint not found.' })
    await expect(fetchSprintClosingComments(7)).rejects.toThrow('Sprint not found.')

    mockFetch(500, null)
    await expect(fetchSprintClosingComments(7)).rejects.toThrow('Sprint closing comments load failed with HTTP 500')
  })
})

/**
 * TASK 054: closeSprint(teamId, entries): POST /api/teams/{teamId}/active-sprint/closing with the
 * same body as validateSprintClosing ({"tasks": entries}). Resolves with the closed sprint unchanged
 * ({id, number, name, team, startedAt, endedAt, taskIds}, as startSprint). Throws on a non-2xx
 * response with the API message when there is one, else "Sprint closing failed with HTTP <status>".
 */
describe('closeSprint', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  const entries = [
    { taskId: 1, doneStoryPoints: 3, remainingStoryPoints: null },
    { taskId: 2, doneStoryPoints: 1, remainingStoryPoints: 4, comment: 'Bigger' },
  ]

  it('POSTs the closing values and resolves with the closed sprint', async () => {
    const sprint = {
      id: 12,
      number: 3,
      name: 'Sprint 3 - Core',
      team: { id: 4, name: 'Core', archived: false },
      startedAt: '2026-11-01T09:15:30.123+00:00',
      endedAt: '2026-11-04T17:02:11.456+00:00',
      taskIds: [1, 2],
    }
    const fetchMock = mockFetch(200, sprint)

    await expect(closeSprint(4, entries)).resolves.toEqual(sprint)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/teams/4/active-sprint/closing')
    expect(init?.method).toBe('POST')
    expect(init?.headers).toMatchObject({ 'Content-Type': 'application/json', Accept: 'application/json' })
    expect(JSON.parse(init?.body as string)).toEqual({ tasks: entries, confirmed: true })
  })

  it('throws the API message', async () => {
    mockFetch(409, { error: 'No active sprint.' })

    await expect(closeSprint(4, entries)).rejects.toThrow('No active sprint.')
  })

  it('throws a generic message without API message', async () => {
    mockFetch(500, {})

    await expect(closeSprint(4, entries)).rejects.toThrow('Sprint closing failed with HTTP 500')
  })
})
