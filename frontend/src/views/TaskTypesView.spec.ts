import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import {
  DUPLICATE_NAME_ERROR,
  TOO_LONG_NAME_MESSAGE,
  installTaskTypeBackend,
  type FakeTaskTypeBackend,
  type TaskTypeCall,
} from '../testing/fakeTaskTypeBackend'

/** What wrapper.get() returns. */
type Element_ = ReturnType<VueWrapper['get']>

/**
 * TASK 084: écran « Types » (/types) — liste globale des types, création, renommage et
 * suppression globale avec réaffectation. API and fake backend: src/testing/fakeTaskTypeBackend.ts.
 *
 * DOM contract (inside data-testid="view-task-types"):
 * - create form: input `task-type-create-name`, button `task-type-create-submit`;
 * - one `task-type-row` per non-deleted type (data-task-type-id), ordered by name, with
 *   `task-type-name` and buttons `task-type-rename`, `task-type-delete`;
 * - rename: `task-type-rename` shows, in the row, input `task-type-rename-input` (prefilled) and
 *   button `task-type-rename-submit`;
 * - errors: an element `task-types-error` (role="alert") showing the API "error" (409/422 {"error"})
 *   or, for a request validation failure (422 problem+json {"title", "detail", "violations":
 *   [{"propertyPath", "title"}]}), the "title" of the first violation;
 * - global deletion: `task-type-delete` loads GET /api/task-types/{id}/deletion-impact and opens
 *   `task-type-deletion-dialog` (role="dialog"), nothing is deleted yet. It shows
 *   `task-type-deletion-task-count` (the number of tasks, all of them will be reassigned), one
 *   `task-type-deletion-team` per concerned team (data-team-id, team name) and
 *   `task-type-deletion-dissociation`, the notice that the type will be dissociated from those
 *   teams (decision of TASK 084: the implicit dissociation of TASK 025 prevails). When the type
 *   is used by a task, a `<select>` `task-type-deletion-replacement` (empty first option,
 *   then the other types; option value = type id) must be chosen: `task-type-deletion-confirm`
 *   stays disabled until then, then sends DELETE {replacementTaskTypeId, confirmed: true}. A type
 *   used by no task, associated with teams or not, is deleted without replacement (DELETE
 *   {confirmed: true}, TASK 155; implicit dissociation, TASK 169): no replacement is offered.
 *   `task-type-deletion-cancel` closes the dialog without any DELETE.
 */

const BUG = { id: 1, name: 'Bug' }
const FEATURE = { id: 2, name: 'Feature' }
const SPIKE = { id: 3, name: 'Spike' }
const CHORE = { id: 4, name: 'Chore' }

const ALPHA = { id: 10, name: 'Alpha', archived: false }
const BRAVO = { id: 11, name: 'Bravo', archived: true }
const CHARLIE = { id: 12, name: 'Charlie', archived: false }

function setup(overrides: Partial<FakeTaskTypeBackend> = {}) {
  return installTaskTypeBackend({
    types: [FEATURE, BUG, SPIKE],
    teams: [ALPHA, BRAVO, CHARLIE],
    members: { [ALPHA.id]: [1], [CHARLIE.id]: [2] },
    ...overrides,
  })
}

async function openTypes(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/types')
  await flushPromises()
  return wrapper
}

function row(wrapper: VueWrapper, id: number): Element_ {
  return wrapper.get(`[data-testid="task-type-row"][data-task-type-id="${id}"]`)
}

function rowNames(wrapper: VueWrapper): string[] {
  return wrapper
    .findAll('[data-testid="task-type-row"]')
    .map((item) => item.get('[data-testid="task-type-name"]').text())
}

async function click(target: Element_): Promise<void> {
  await target.trigger('click')
  await flushPromises()
}

function sent(calls: TaskTypeCall[], method: string, url: string): TaskTypeCall[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === url)
}

function errorText(wrapper: VueWrapper): string {
  const error = wrapper.get('[data-testid="task-types-error"]')
  expect(error.attributes('role')).toBe('alert')
  return error.text()
}

function dialog(wrapper: VueWrapper): Element_ {
  return wrapper.get('[data-testid="task-type-deletion-dialog"]')
}

describe('écran Types (TASK 084)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  describe('liste globale', () => {
    it('is rendered in the /types section and lists the types ordered by name', async () => {
      setup()

      const wrapper = await openTypes()

      expect(wrapper.find('[data-testid="view-task-types"]').exists()).toBe(true)
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature', 'Spike'])
    })

    it('does not list deleted types', async () => {
      setup({ types: [BUG, { ...FEATURE, deleted: true }] })

      const wrapper = await openTypes()

      expect(rowNames(wrapper)).toEqual(['Bug'])
    })
  })

  describe('création et renommage', () => {
    it('lets any developer create a type', async () => {
      const { calls, backend } = setup()
      const wrapper = await openTypes()

      await wrapper.get('[data-testid="task-type-create-name"]').setValue('Incident')
      await click(wrapper.get('[data-testid="task-type-create-submit"]'))

      expect(sent(calls, 'POST', '/api/task-types').map((call) => call.body)).toEqual([{ name: 'Incident' }])
      expect(backend.types.some((type) => type.name === 'Incident')).toBe(true)
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature', 'Incident', 'Spike'])
      expect(wrapper.find('[data-testid="task-types-error"]').exists()).toBe(false)
    })

    it('lets any developer rename a type', async () => {
      const { calls } = setup()
      const wrapper = await openTypes()

      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-rename"]'))
      const input = row(wrapper, SPIKE.id).get('[data-testid="task-type-rename-input"]')
      expect((input.element as HTMLInputElement).value).toBe('Spike')
      await input.setValue('Investigation')
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-rename-submit"]'))

      expect(sent(calls, 'PATCH', `/api/task-types/${SPIKE.id}`).map((call) => call.body)).toEqual([
        { name: 'Investigation' },
      ])
      expect(row(wrapper, SPIKE.id).get('[data-testid="task-type-name"]').text()).toBe('Investigation')
    })

    it('shows the 409 refusal of a name already used', async () => {
      setup()
      const wrapper = await openTypes()

      await wrapper.get('[data-testid="task-type-create-name"]').setValue('bug')
      await click(wrapper.get('[data-testid="task-type-create-submit"]'))

      expect(errorText(wrapper)).toContain(DUPLICATE_NAME_ERROR('bug'))
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature', 'Spike'])
    })

    it('shows the 409 refusal of a rename to the name of another type and keeps the old name', async () => {
      setup()
      const wrapper = await openTypes()

      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-rename"]'))
      await row(wrapper, SPIKE.id).get('[data-testid="task-type-rename-input"]').setValue('Feature')
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-rename-submit"]'))

      expect(errorText(wrapper)).toContain(DUPLICATE_NAME_ERROR('Feature'))
      expect(rowNames(wrapper)).toContain('Spike')
    })

    it('shows the 422 violation message of an invalid name', async () => {
      const { backend } = setup()
      const wrapper = await openTypes()

      await wrapper.get('[data-testid="task-type-create-name"]').setValue('x'.repeat(256))
      await click(wrapper.get('[data-testid="task-type-create-submit"]'))

      expect(errorText(wrapper)).toContain(TOO_LONG_NAME_MESSAGE)
      expect(backend.types).toHaveLength(3)
    })
  })

  describe('suppression globale', () => {
    const used = {
      associations: [
        { teamId: CHARLIE.id, typeId: SPIKE.id, requiredApprovals: 2, storyPointsRequired: true },
        { teamId: ALPHA.id, typeId: SPIKE.id, requiredApprovals: 1, storyPointsRequired: false },
        { teamId: ALPHA.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
      ],
      tasks: [
        { id: 1, teamId: ALPHA.id, typeId: SPIKE.id, done: false },
        { id: 2, teamId: ALPHA.id, typeId: SPIKE.id, done: true },
        { id: 3, teamId: CHARLIE.id, typeId: SPIKE.id, done: false },
      ],
    }

    it('warns that every task will be reassigned and lists the concerned teams before any deletion', async () => {
      const { calls } = setup(used)
      const wrapper = await openTypes()

      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))

      expect(sent(calls, 'GET', `/api/task-types/${SPIKE.id}/deletion-impact`)).toHaveLength(1)
      expect(sent(calls, 'DELETE', `/api/task-types/${SPIKE.id}`)).toHaveLength(0)
      const confirmation = dialog(wrapper)
      expect(confirmation.attributes('role')).toBe('dialog')
      expect(confirmation.get('[data-testid="task-type-deletion-task-count"]').text()).toContain('3')
      expect(
        confirmation.findAll('[data-testid="task-type-deletion-team"]').map((team) => team.attributes('data-team-id')),
      ).toEqual([String(ALPHA.id), String(CHARLIE.id)])
      expect(confirmation.text()).toContain('Alpha')
      expect(confirmation.text()).toContain('Charlie')
      expect(confirmation.find('[data-testid="task-type-deletion-dissociation"]').exists()).toBe(true)
    })

    it('requires a replacement among the other types before confirming', async () => {
      setup(used)
      const wrapper = await openTypes()
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))

      const select = dialog(wrapper).get('[data-testid="task-type-deletion-replacement"]')
      const options = select
        .findAll('option')
        .map((option) => option.attributes('value'))
        .filter((value) => value)
      expect(options).toEqual([String(BUG.id), String(FEATURE.id)])
      expect(
        dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]').attributes('disabled'),
      ).toBeDefined()

      await select.setValue(String(FEATURE.id))

      expect(
        dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]').attributes('disabled'),
      ).toBeUndefined()
    })

    it('deletes the type with the chosen replacement once confirmed', async () => {
      const { calls, backend } = setup(used)
      const wrapper = await openTypes()
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))

      await dialog(wrapper).get('[data-testid="task-type-deletion-replacement"]').setValue(String(FEATURE.id))
      await click(dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]'))

      expect(sent(calls, 'DELETE', `/api/task-types/${SPIKE.id}`).map((call) => call.body)).toEqual([
        { replacementTaskTypeId: FEATURE.id, confirmed: true },
      ])
      expect(backend.tasks.every((task) => task.typeId === FEATURE.id)).toBe(true)
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature'])
      expect(wrapper.find('[data-testid="task-type-deletion-dialog"]').exists()).toBe(false)
    })

    it('cancels without deleting anything', async () => {
      const { calls } = setup(used)
      const wrapper = await openTypes()
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))

      await click(dialog(wrapper).get('[data-testid="task-type-deletion-cancel"]'))

      expect(wrapper.find('[data-testid="task-type-deletion-dialog"]').exists()).toBe(false)
      expect(sent(calls, 'DELETE', `/api/task-types/${SPIKE.id}`)).toHaveLength(0)
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature', 'Spike'])
    })

    it('deletes a free type without replacement after confirmation', async () => {
      const { calls } = setup({ types: [BUG, FEATURE, SPIKE, CHORE] })
      const wrapper = await openTypes()

      await click(row(wrapper, CHORE.id).get('[data-testid="task-type-delete"]'))
      const confirmation = dialog(wrapper)
      expect(confirmation.get('[data-testid="task-type-deletion-task-count"]').text()).toContain('0')
      expect(confirmation.findAll('[data-testid="task-type-deletion-team"]')).toHaveLength(0)
      expect(sent(calls, 'DELETE', `/api/task-types/${CHORE.id}`)).toHaveLength(0)

      await click(confirmation.get('[data-testid="task-type-deletion-confirm"]'))

      const deletions = sent(calls, 'DELETE', `/api/task-types/${CHORE.id}`)
      expect(deletions).toHaveLength(1)
      expect(deletions[0].body).toEqual({ confirmed: true })
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature', 'Spike'])
    })

    it('deletes a type only associated with teams without replacement (implicit dissociation, TASK 169)', async () => {
      const { calls, backend } = setup({
        associations: [
          { teamId: ALPHA.id, typeId: SPIKE.id, requiredApprovals: 2, storyPointsRequired: true },
          { teamId: BRAVO.id, typeId: SPIKE.id, requiredApprovals: 1, storyPointsRequired: false },
        ],
      })
      const wrapper = await openTypes()

      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))
      expect(dialog(wrapper).get('[data-testid="task-type-deletion-task-count"]').text()).toContain('0')
      expect(dialog(wrapper).find('[data-testid="task-type-deletion-dissociation"]').exists()).toBe(true)
      expect(dialog(wrapper).find('[data-testid="task-type-deletion-replacement"]').exists()).toBe(false)
      expect(dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]').attributes('disabled')).toBeUndefined()
      await click(dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]'))

      expect(sent(calls, 'DELETE', `/api/task-types/${SPIKE.id}`).map((call) => call.body)).toEqual([{ confirmed: true }])
      expect(backend.associations.some((association) => association.typeId === SPIKE.id)).toBe(false)
      // No replacement associated with the teams.
      expect(backend.associations).toEqual([])
      expect(rowNames(wrapper)).toEqual(['Bug', 'Feature'])
    })

    it('shows the 422 refusal of an invalid replacement and keeps the type', async () => {
      const { backend } = setup(used)
      const wrapper = await openTypes()
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))
      await dialog(wrapper).get('[data-testid="task-type-deletion-replacement"]').setValue(String(FEATURE.id))
      // Someone else deleted the replacement meanwhile.
      backend.types.find((type) => type.id === FEATURE.id)!.deleted = true

      await click(dialog(wrapper).get('[data-testid="task-type-deletion-confirm"]'))

      expect(errorText(wrapper)).toContain('Replacement task type not found.')
      expect(backend.types.find((type) => type.id === SPIKE.id)!.deleted).toBeFalsy()
      expect(rowNames(wrapper)).toContain('Spike')
    })

    it('never offers the type itself as its replacement', async () => {
      setup(used)
      const wrapper = await openTypes()
      await click(row(wrapper, SPIKE.id).get('[data-testid="task-type-delete"]'))

      const values = dialog(wrapper)
        .get('[data-testid="task-type-deletion-replacement"]')
        .findAll('option')
        .map((option) => option.attributes('value'))

      expect(values).not.toContain(String(SPIKE.id))
    })
  })
})
