import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installTaskTypeBackend, type FakeTaskTypeBackend, type TaskTypeCall } from '../testing/fakeTaskTypeBackend'

/** What wrapper.get() returns. */
type Element_ = ReturnType<VueWrapper['get']>

/**
 * TASK 128: the global deletion dialog lists every team which will receive the replacement —
 * the teams associated with the type AND the teams having tasks of it without association — with
 * the number of tasks reassigned in each team, before confirmation.
 *
 * API: GET /api/task-types/{id}/deletion-impact -> {taskCount, teams: [{id, name, archived,
 * associated, taskCount}]} (fake: src/testing/fakeTaskTypeBackend.ts).
 *
 * DOM contract (in addition to TaskTypesView.spec.ts), inside `task-type-deletion-dialog`:
 * - one `task-type-deletion-team` (data-team-id) per team of the impact, in the API order,
 *   showing the team name;
 * - inside each of them, `task-type-deletion-team-task-count`, whose text contains the number of
 *   tasks of the type in that team (the tasks which will be reassigned there, 0 included).
 */

const BUG = { id: 1, name: 'Bug' }
const FEATURE = { id: 2, name: 'Feature' }
const SPIKE = { id: 3, name: 'Spike' }

const ALPHA = { id: 10, name: 'Alpha', archived: false }
const BRAVO = { id: 11, name: 'Bravo', archived: false }
const CHARLIE = { id: 12, name: 'Charlie', archived: false }
const DELTA = { id: 13, name: 'Delta', archived: true }
const ECHO = { id: 14, name: 'Echo', archived: false }

/**
 * Alpha: associated with Spike, 2 tasks; Bravo: tasks only (3); Charlie: associated, no task;
 * Delta (archived): tasks only (1); Echo: unrelated (Bug only).
 */
function setup(overrides: Partial<FakeTaskTypeBackend> = {}) {
  return installTaskTypeBackend({
    types: [FEATURE, BUG, SPIKE],
    teams: [ALPHA, BRAVO, CHARLIE, DELTA, ECHO],
    members: { [ALPHA.id]: [1] },
    associations: [
      { teamId: ALPHA.id, typeId: SPIKE.id, requiredApprovals: 2, storyPointsRequired: true },
      { teamId: CHARLIE.id, typeId: SPIKE.id, requiredApprovals: 1, storyPointsRequired: false },
      { teamId: BRAVO.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
      { teamId: ECHO.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
    ],
    tasks: [
      { id: 1, teamId: ALPHA.id, typeId: SPIKE.id, done: false },
      { id: 2, teamId: ALPHA.id, typeId: SPIKE.id, done: true },
      { id: 3, teamId: BRAVO.id, typeId: SPIKE.id, done: false },
      { id: 4, teamId: BRAVO.id, typeId: SPIKE.id, done: true },
      { id: 5, teamId: BRAVO.id, typeId: SPIKE.id, done: false },
      { id: 6, teamId: BRAVO.id, typeId: BUG.id, done: false },
      { id: 7, teamId: DELTA.id, typeId: SPIKE.id, done: true },
      { id: 8, teamId: ECHO.id, typeId: BUG.id, done: false },
    ],
    ...overrides,
  })
}

async function openDeletion(typeId: number): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/types')
  await flushPromises()
  await wrapper.get(`[data-testid="task-type-row"][data-task-type-id="${typeId}"] [data-testid="task-type-delete"]`).trigger('click')
  await flushPromises()
  return wrapper
}

function dialog(wrapper: VueWrapper): Element_ {
  return wrapper.get('[data-testid="task-type-deletion-dialog"]')
}

function firstNumber(text: string): number {
  const match = text.match(/\d+/)
  expect(match, `a number in "${text}"`).not.toBeNull()
  return Number(match![0])
}

/** [team id, task count shown] for each listed team, in display order. */
function shownTeams(wrapper: VueWrapper): [number, number][] {
  return dialog(wrapper)
    .findAll('[data-testid="task-type-deletion-team"]')
    .map((team) => [
      Number(team.attributes('data-team-id')),
      firstNumber(team.get('[data-testid="task-type-deletion-team-task-count"]').text()),
    ])
}

function sent(calls: TaskTypeCall[], method: string, url: string): TaskTypeCall[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === url)
}

describe('suppression globale — équipes recevant le remplacement (TASK 128)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('lists the associated teams and the teams with tasks but no association, with the tasks reassigned in each', async () => {
    const { calls } = setup()

    const wrapper = await openDeletion(SPIKE.id)

    expect(sent(calls, 'DELETE', `/api/task-types/${SPIKE.id}`)).toHaveLength(0)
    expect(shownTeams(wrapper)).toEqual([
      [ALPHA.id, 2],
      [BRAVO.id, 3],
      [CHARLIE.id, 0],
      [DELTA.id, 1],
    ])
    const teams = dialog(wrapper).findAll('[data-testid="task-type-deletion-team"]')
    expect(teams.map((team) => team.text())).toEqual([
      expect.stringContaining('Alpha'),
      expect.stringContaining('Bravo'),
      expect.stringContaining('Charlie'),
      expect.stringContaining('Delta'),
    ])
    expect(dialog(wrapper).text()).not.toContain('Echo')
  })

  it('lists a team using the type only through tasks (no association at all)', async () => {
    setup({
      associations: [],
      tasks: [{ id: 1, teamId: BRAVO.id, typeId: SPIKE.id, done: false }],
    })

    const wrapper = await openDeletion(SPIKE.id)

    expect(shownTeams(wrapper)).toEqual([[BRAVO.id, 1]])
    expect(dialog(wrapper).get('[data-testid="task-type-deletion-team"]').text()).toContain('Bravo')
  })

  it('shows per-team counts whose total is the announced total and the number really reassigned', async () => {
    const { backend } = setup()
    const wrapper = await openDeletion(SPIKE.id)
    const shownTotal = shownTeams(wrapper).reduce((sum, [, count]) => sum + count, 0)
    const announced = firstNumber(dialog(wrapper).get('[data-testid="task-type-deletion-task-count"]').text())
    const featureBefore = backend.tasks.filter((task) => task.typeId === FEATURE.id).length

    await dialog(wrapper).get('[data-testid="task-type-deletion-replacement"]').setValue(String(FEATURE.id))
    await dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]').trigger('click')
    await flushPromises()

    const reassigned = backend.tasks.filter((task) => task.typeId === FEATURE.id).length - featureBefore
    expect(shownTotal).toBe(6)
    expect(announced).toBe(shownTotal)
    expect(reassigned).toBe(shownTotal)
    // Every listed team now holds the replacement.
    for (const teamId of [ALPHA.id, BRAVO.id, CHARLIE.id, DELTA.id]) {
      expect(backend.associations.some((a) => a.teamId === teamId && a.typeId === FEATURE.id)).toBe(true)
    }
  })
})
