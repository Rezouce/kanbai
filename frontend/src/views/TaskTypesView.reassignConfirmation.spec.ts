import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installTaskTypeBackend, type FakeTaskTypeBackend, type TaskTypeCall } from '../testing/fakeTaskTypeBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/** What wrapper.get() returns. */
type Element_ = ReturnType<VueWrapper['get']>

/**
 * TASK 111: the reassignment of a task type (global deletion with replacement, TASK 024;
 * dissociation with reassignment, TASK 025) announces consequencesOf('reassign-type') before
 * anything is sent. Fake backend: src/testing/fakeTaskTypeBackend.ts. Existing contracts:
 * TaskTypesView.spec.ts, TaskTypesViewDeletionImpact.spec.ts, TeamTaskTypes.spec.ts.
 *
 * Contract:
 * - Deletion dialog (`task-type-deletion-dialog`): once a replacement is chosen in
 *   `task-type-deletion-replacement`, the dialog lists one [data-testid="reassign-type-consequence"]
 *   per line of consequencesOf('reassign-type', {typeName, replacementName, taskCount:
 *   deletion impact taskCount}) (no scope: the type is then deleted). None before the choice.
 * - Dissociation dialog (`dissociation-dialog`): once the replacement and the scope are chosen,
 *   it lists [data-testid="reassign-type-consequence"] lines of consequencesOf('reassign-type',
 *   {typeName, replacementName, scope, taskCount}). For the scope "all", taskCount is the number
 *   of tasks of the team using the type (teams[].taskCount of
 *   GET /api/task-types/{id}/deletion-impact). For "unfinished", the To do / In progress scope is
 *   announced (no unknown count shown as 0). None before both choices.
 * - Nothing is sent before the confirmation button of the dialog; cancelling sends nothing.
 */

const BUG = { id: 1, name: 'Bug' }
const FEATURE = { id: 2, name: 'Feature' }
const SPIKE = { id: 3, name: 'Spike' }

const ALPHA = { id: 10, name: 'Alpha', archived: false }
const CHARLIE = { id: 12, name: 'Charlie', archived: false }

const ALICE_ID = 1

function setup(overrides: Partial<FakeTaskTypeBackend> = {}) {
  return installTaskTypeBackend({
    types: [BUG, FEATURE, SPIKE],
    teams: [ALPHA, CHARLIE],
    members: { [ALPHA.id]: [ALICE_ID], [CHARLIE.id]: [ALICE_ID] },
    associations: [
      { teamId: ALPHA.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
      { teamId: ALPHA.id, typeId: FEATURE.id, requiredApprovals: 1, storyPointsRequired: false },
      { teamId: CHARLIE.id, typeId: BUG.id, requiredApprovals: 3, storyPointsRequired: true },
    ],
    tasks: [
      { id: 1, teamId: ALPHA.id, typeId: BUG.id, done: false },
      { id: 2, teamId: ALPHA.id, typeId: BUG.id, done: true },
      { id: 3, teamId: CHARLIE.id, typeId: BUG.id, done: false },
    ],
    ...overrides,
  })
}

async function click(target: Element_): Promise<void> {
  await target.trigger('click')
  await flushPromises()
}

function sent(calls: TaskTypeCall[], method: string, url: string): TaskTypeCall[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === url)
}

function lines(scope: Element_): string[] {
  return scope.findAll('[data-testid="reassign-type-consequence"]').map((line) => line.text())
}

describe('reassignment of a task type: reassign-type confirmation (TASK 111)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  describe('global deletion with replacement', () => {
    async function openDeletion(): Promise<VueWrapper> {
      const { wrapper } = await mountApp('/types')
      await flushPromises()
      await click(wrapper.get(`[data-testid="task-type-row"][data-task-type-id="${BUG.id}"]`).get('[data-testid="task-type-delete"]'))
      return wrapper
    }

    const dialog = (wrapper: VueWrapper): Element_ => wrapper.get('[data-testid="task-type-deletion-dialog"]')

    it('announces reassign-type once the replacement is chosen, before any DELETE', async () => {
      const { calls } = setup()
      const wrapper = await openDeletion()

      expect(lines(dialog(wrapper))).toEqual([])

      await dialog(wrapper).get('[data-testid="task-type-deletion-replacement"]').setValue(String(FEATURE.id))
      await flushPromises()

      expect(lines(dialog(wrapper))).toEqual(
        consequencesOf('reassign-type', { typeName: 'Bug', replacementName: 'Feature', taskCount: 3 }),
      )
      expect(sent(calls, 'DELETE', `/api/task-types/${BUG.id}`)).toHaveLength(0)

      await click(dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]'))

      expect(sent(calls, 'DELETE', `/api/task-types/${BUG.id}`).map((call) => call.body)).toEqual([
        { replacementTaskTypeId: FEATURE.id, confirmed: true },
      ])
    })

    it('cancelling sends nothing', async () => {
      const { calls, backend } = setup()
      const wrapper = await openDeletion()
      await dialog(wrapper).get('[data-testid="task-type-deletion-replacement"]').setValue(String(FEATURE.id))
      await flushPromises()

      await click(dialog(wrapper).get('[data-testid="task-type-deletion-cancel"]'))

      expect(calls.filter((call) => call.method === 'DELETE')).toEqual([])
      expect(backend.tasks.map((task) => task.typeId)).toEqual([BUG.id, BUG.id, BUG.id])
    })
  })

  describe('dissociation with reassignment', () => {
    async function openDissociation(): Promise<VueWrapper> {
      const { wrapper } = await mountApp('/types')
      await flushPromises()
      await wrapper.get('[data-testid="team-task-types-team"]').setValue(String(ALPHA.id))
      await flushPromises()
      await click(
        wrapper
          .get(`[data-testid="team-task-type-row"][data-task-type-id="${BUG.id}"]`)
          .get('[data-testid="team-task-type-dissociate"]'),
      )
      return wrapper
    }

    const dialog = (wrapper: VueWrapper): Element_ => wrapper.get('[data-testid="dissociation-dialog"]')
    const reassignments = (calls: TaskTypeCall[]) =>
      sent(calls, 'DELETE', `/api/teams/${ALPHA.id}/task-types/${BUG.id}`).filter((call) => call.body !== undefined && call.body !== null)

    it('announces reassign-type with the scope "all" and the number of tasks of the team, before sending', async () => {
      const { calls } = setup()
      const wrapper = await openDissociation()

      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      await flushPromises()
      expect(lines(dialog(wrapper))).toEqual([])

      await dialog(wrapper).get('[data-testid="dissociation-scope-all"]').setValue(true)
      await flushPromises()

      expect(lines(dialog(wrapper))).toEqual(
        consequencesOf('reassign-type', { typeName: 'Bug', replacementName: 'Feature', scope: 'all', taskCount: 2 }),
      )
      expect(reassignments(calls)).toEqual([])

      await click(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))

      expect(reassignments(calls).map((call) => call.body)).toEqual([{ replacementTaskTypeId: FEATURE.id, scope: 'all' }])
    })

    it('announces the scope "unfinished" (To do and In progress) before sending', async () => {
      const { calls } = setup()
      const wrapper = await openDissociation()

      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      await dialog(wrapper).get('[data-testid="dissociation-scope-unfinished"]').setValue(true)
      await flushPromises()

      const text = lines(dialog(wrapper)).join('\n')
      expect(text).toContain('Bug')
      expect(text).toContain('Feature')
      expect(text).toMatch(/To do/)
      expect(text).toMatch(/In progress/)
      expect(text).toMatch(/Done/)
      // The team count includes Done tasks: no count is announced for the partial scope.
      expect(text).not.toMatch(/\(\d+\)/)
      expect(reassignments(calls)).toEqual([])
    })

    it('cancelling sends no reassignment', async () => {
      const { calls, backend } = setup()
      const wrapper = await openDissociation()
      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      await dialog(wrapper).get('[data-testid="dissociation-scope-all"]').setValue(true)
      await flushPromises()

      await click(dialog(wrapper).get('[data-testid="dissociation-cancel"]'))

      expect(reassignments(calls)).toEqual([])
      expect(backend.tasks.map((task) => task.typeId)).toEqual([BUG.id, BUG.id, BUG.id])
      expect(backend.associations.some((a) => a.teamId === ALPHA.id && a.typeId === BUG.id)).toBe(true)
    })
  })
})
