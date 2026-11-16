import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import {
  NEGATIVE_APPROVALS_MESSAGE,
  NOT_MEMBER_ERROR,
  STILL_USED_ERROR,
  installTaskTypeBackend,
  type FakeTaskTypeBackend,
  type TaskTypeCall,
} from '../testing/fakeTaskTypeBackend'

/** What wrapper.get() returns. */
type Element_ = ReturnType<VueWrapper['get']>

/**
 * TASK 084: écran « Types » (/types), partie équipe — association, dissociation avec
 * réaffectation et règles type/équipe. API and fake backend: src/testing/fakeTaskTypeBackend.ts.
 * The current developer is Alice (GET /api/me, id 1); membership is read with
 * GET /api/teams/{id}/members.
 *
 * DOM contract (inside data-testid="view-task-types"):
 * - `<select>` `team-task-types-team`: empty first option, then the teams, archived ones included
 *   (GET /api/teams?includeArchived=true, TASK 169; option value = team id). Choosing a team loads
 *   GET /api/teams/{id}/task-types and its members;
 * - `team-task-types-defaults`: the default rules of a new association, shown to the user
 *   ("2" approvals, story points "obligatoires");
 * - one `team-task-type-row` per association (data-task-type-id), with `team-task-type-name`,
 *   an `<input type="number">` `team-task-type-approvals` (min 0), a checkbox
 *   `team-task-type-story-points` and a button `team-task-type-save-rules` sending
 *   PATCH {requiredApprovals: int, storyPointsRequired: bool}. Any developer may edit the rules;
 * - members of the team only: a `<select>` `team-task-type-candidates` (types not associated
 *   yet, option value = type id), a button `team-task-type-associate` (PUT) and, in each row, a
 *   button `team-task-type-dissociate`. A non-member sees none of them but a notice
 *   `team-task-types-not-member`;
 * - dissociation: `team-task-type-dissociate` sends DELETE without body. 204: the row disappears.
 *   409 (tasks of the team use the type): nothing is dissociated and `dissociation-dialog`
 *   (role="dialog") opens with the API message, a `<select>` `dissociation-replacement` (empty
 *   first option, then the OTHER types associated with the team) and two radios
 *   `dissociation-scope-all` / `dissociation-scope-unfinished`, none checked: the scope is an
 *   explicit choice. `dissociation-confirm` stays disabled until both are chosen, then sends
 *   DELETE {replacementTaskTypeId, scope}; `dissociation-cancel` closes without request;
 * - errors (403, 409, 422): `task-types-error` (role="alert") with the API "error" or, for a
 *   request validation failure (problem+json), the "title" of the first violation.
 */

const BUG = { id: 1, name: 'Bug' }
const FEATURE = { id: 2, name: 'Feature' }
const SPIKE = { id: 3, name: 'Spike' }

const ALPHA = { id: 10, name: 'Alpha', archived: false }
const BRAVO = { id: 11, name: 'Bravo', archived: true }
const CHARLIE = { id: 12, name: 'Charlie', archived: false }

const ALICE_ID = 1
const BOB_ID = 2

function setup(overrides: Partial<FakeTaskTypeBackend> = {}) {
  return installTaskTypeBackend({
    types: [BUG, FEATURE, SPIKE],
    teams: [ALPHA, BRAVO, CHARLIE],
    members: { [ALPHA.id]: [ALICE_ID, BOB_ID], [CHARLIE.id]: [BOB_ID] },
    associations: [
      { teamId: ALPHA.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
      { teamId: ALPHA.id, typeId: FEATURE.id, requiredApprovals: 1, storyPointsRequired: false },
      { teamId: CHARLIE.id, typeId: BUG.id, requiredApprovals: 3, storyPointsRequired: true },
    ],
    ...overrides,
  })
}

async function openTeam(teamId: number): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/types')
  await flushPromises()
  await wrapper.get('[data-testid="team-task-types-team"]').setValue(String(teamId))
  await flushPromises()
  return wrapper
}

function row(wrapper: VueWrapper, typeId: number): Element_ {
  return wrapper.get(`[data-testid="team-task-type-row"][data-task-type-id="${typeId}"]`)
}

function rowIds(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid="team-task-type-row"]').map((item) => item.attributes('data-task-type-id')!)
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
  return wrapper.get('[data-testid="dissociation-dialog"]')
}

function isDisabled(target: Element_): boolean {
  return (target.element as HTMLButtonElement).disabled
}

describe('écran Types, partie équipe (TASK 084)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  describe("types d'une équipe et règles", () => {
    it('offers the teams, archived ones included, and lists the types of the chosen team with their rules', async () => {
      const { calls } = setup()
      const wrapper = await openTeam(ALPHA.id)

      const teams = wrapper
        .get('[data-testid="team-task-types-team"]')
        .findAll('option')
        .map((option) => option.attributes('value'))
        .filter((value) => value)
      expect(teams).toEqual([String(ALPHA.id), String(BRAVO.id), String(CHARLIE.id)])
      expect(sent(calls, 'GET', `/api/teams/${ALPHA.id}/task-types`)).toHaveLength(1)

      expect(rowIds(wrapper)).toEqual([String(BUG.id), String(FEATURE.id)])
      expect(row(wrapper, BUG.id).get('[data-testid="team-task-type-name"]').text()).toBe('Bug')
      expect((row(wrapper, BUG.id).get('[data-testid="team-task-type-approvals"]').element as HTMLInputElement).value).toBe('2')
      expect((row(wrapper, BUG.id).get('[data-testid="team-task-type-story-points"]').element as HTMLInputElement).checked).toBe(true)
      expect((row(wrapper, FEATURE.id).get('[data-testid="team-task-type-approvals"]').element as HTMLInputElement).value).toBe('1')
      expect((row(wrapper, FEATURE.id).get('[data-testid="team-task-type-story-points"]').element as HTMLInputElement).checked).toBe(false)
    })

    it('shows the default rules (2 approvals, story points required)', async () => {
      setup()
      const wrapper = await openTeam(ALPHA.id)

      const defaults = wrapper.get('[data-testid="team-task-types-defaults"]').text()
      expect(defaults).toContain('2')
      expect(defaults.toLowerCase()).toContain('obligatoire')
    })

    it('lets a developer change both rules', async () => {
      const { calls, backend } = setup()
      const wrapper = await openTeam(ALPHA.id)

      await row(wrapper, BUG.id).get('[data-testid="team-task-type-approvals"]').setValue('0')
      await row(wrapper, BUG.id).get('[data-testid="team-task-type-story-points"]').setValue(false)
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-save-rules"]'))

      expect(sent(calls, 'PATCH', `/api/teams/${ALPHA.id}/task-types/${BUG.id}`).map((call) => call.body)).toEqual([
        { requiredApprovals: 0, storyPointsRequired: false },
      ])
      expect(backend.associations.find((a) => a.teamId === ALPHA.id && a.typeId === BUG.id)).toMatchObject({
        requiredApprovals: 0,
        storyPointsRequired: false,
      })
      expect(wrapper.find('[data-testid="task-types-error"]').exists()).toBe(false)
    })

    it('lets a non-member change the rules', async () => {
      const { calls } = setup()
      const wrapper = await openTeam(CHARLIE.id)

      await row(wrapper, BUG.id).get('[data-testid="team-task-type-approvals"]').setValue('4')
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-save-rules"]'))

      expect(sent(calls, 'PATCH', `/api/teams/${CHARLIE.id}/task-types/${BUG.id}`).map((call) => call.body)).toEqual([
        { requiredApprovals: 4, storyPointsRequired: true },
      ])
    })

    it('never saves a negative number of approvals and shows why', async () => {
      const { backend } = setup()
      const wrapper = await openTeam(ALPHA.id)

      await row(wrapper, BUG.id).get('[data-testid="team-task-type-approvals"]').setValue('-1')
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-save-rules"]'))

      expect(wrapper.find('[data-testid="task-types-error"]').exists()).toBe(true)
      expect(backend.associations.find((a) => a.teamId === ALPHA.id && a.typeId === BUG.id)!.requiredApprovals).toBe(2)
    })

    it('shows the 422 violation message returned by the API', async () => {
      setup()
      const wrapper = await openTeam(ALPHA.id)
      // The approvals input enforces min=0 on the client; the API message must still be shown
      // when the API refuses the rules (e.g. a value the client could not check).
      const fetchMock = vi.mocked(globalThis.fetch)
      const original = fetchMock.getMockImplementation()!
      fetchMock.mockImplementation(async (input: RequestInfo | URL, init?: RequestInit) => {
        if ((init?.method ?? 'GET').toUpperCase() === 'PATCH') {
          return {
            ok: false,
            status: 422,
            json: async () => ({
              type: 'https://symfony.com/errors/validation',
              title: 'Validation Failed',
              status: 422,
              detail: `requiredApprovals: ${NEGATIVE_APPROVALS_MESSAGE}`,
              violations: [{ propertyPath: 'requiredApprovals', title: NEGATIVE_APPROVALS_MESSAGE }],
            }),
            text: async () => '',
          } as unknown as Response
        }
        return original(input, init)
      })

      await row(wrapper, BUG.id).get('[data-testid="team-task-type-approvals"]').setValue('3')
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-save-rules"]'))

      expect(errorText(wrapper)).toContain(NEGATIVE_APPROVALS_MESSAGE)
    })
  })

  describe('association (membres uniquement)', () => {
    it('lets a member associate a type not associated yet, with the default rules', async () => {
      const { calls } = setup()
      const wrapper = await openTeam(ALPHA.id)

      const select = wrapper.get('[data-testid="team-task-type-candidates"]')
      const candidates = select
        .findAll('option')
        .map((option) => option.attributes('value'))
        .filter((value) => value)
      expect(candidates).toEqual([String(SPIKE.id)])

      await select.setValue(String(SPIKE.id))
      await click(wrapper.get('[data-testid="team-task-type-associate"]'))

      expect(sent(calls, 'PUT', `/api/teams/${ALPHA.id}/task-types/${SPIKE.id}`)).toHaveLength(1)
      expect(rowIds(wrapper)).toEqual([String(BUG.id), String(FEATURE.id), String(SPIKE.id)])
      expect((row(wrapper, SPIKE.id).get('[data-testid="team-task-type-approvals"]').element as HTMLInputElement).value).toBe('2')
      expect((row(wrapper, SPIKE.id).get('[data-testid="team-task-type-story-points"]').element as HTMLInputElement).checked).toBe(true)
    })

    it('offers neither association nor dissociation to a non-member', async () => {
      const { calls } = setup()
      const wrapper = await openTeam(CHARLIE.id)

      expect(wrapper.find('[data-testid="team-task-types-not-member"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="team-task-type-associate"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="team-task-type-candidates"]').exists()).toBe(false)
      expect(row(wrapper, BUG.id).find('[data-testid="team-task-type-dissociate"]').exists()).toBe(false)
      expect(calls.filter((call) => call.method === 'PUT' || call.method === 'DELETE')).toHaveLength(0)
    })

    it('shows the members only controls to a member', async () => {
      setup()
      const wrapper = await openTeam(ALPHA.id)

      expect(wrapper.find('[data-testid="team-task-types-not-member"]').exists()).toBe(false)
      expect(row(wrapper, BUG.id).find('[data-testid="team-task-type-dissociate"]').exists()).toBe(true)
    })

    it('shows the 403 refusal when the developer is no longer a member', async () => {
      setup({ forbidden: [ALPHA.id] })
      const wrapper = await openTeam(ALPHA.id)

      await wrapper.get('[data-testid="team-task-type-candidates"]').setValue(String(SPIKE.id))
      await click(wrapper.get('[data-testid="team-task-type-associate"]'))

      expect(errorText(wrapper)).toContain(NOT_MEMBER_ERROR('Alpha'))
      expect(rowIds(wrapper)).toEqual([String(BUG.id), String(FEATURE.id)])
    })
  })

  describe('dissociation avec réaffectation', () => {
    const withTasks = {
      tasks: [
        { id: 1, teamId: ALPHA.id, typeId: BUG.id, done: false },
        { id: 2, teamId: ALPHA.id, typeId: BUG.id, done: true },
        { id: 3, teamId: CHARLIE.id, typeId: BUG.id, done: false },
      ],
    }

    it('dissociates directly a type no task of the team uses', async () => {
      const { calls } = setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)

      await click(row(wrapper, FEATURE.id).get('[data-testid="team-task-type-dissociate"]'))

      const deletions = sent(calls, 'DELETE', `/api/teams/${ALPHA.id}/task-types/${FEATURE.id}`)
      expect(deletions).toHaveLength(1)
      expect(deletions[0].body ?? {}).toEqual({})
      expect(rowIds(wrapper)).toEqual([String(BUG.id)])
      expect(wrapper.find('[data-testid="dissociation-dialog"]').exists()).toBe(false)
    })

    it('refuses to dissociate a used type without reassignment and asks for it', async () => {
      const { backend } = setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)

      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-dissociate"]'))

      expect(backend.associations.some((a) => a.teamId === ALPHA.id && a.typeId === BUG.id)).toBe(true)
      expect(rowIds(wrapper)).toContain(String(BUG.id))
      const reassignment = dialog(wrapper)
      expect(reassignment.attributes('role')).toBe('dialog')
      expect(reassignment.text()).toContain(STILL_USED_ERROR('Bug', 'Alpha'))
      const replacements = reassignment
        .get('[data-testid="dissociation-replacement"]')
        .findAll('option')
        .map((option) => option.attributes('value'))
        .filter((value) => value)
      expect(replacements).toEqual([String(FEATURE.id)])
    })

    it('requires an explicit scope and replacement before confirming', async () => {
      setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-dissociate"]'))

      const all = dialog(wrapper).get('[data-testid="dissociation-scope-all"]')
      const unfinished = dialog(wrapper).get('[data-testid="dissociation-scope-unfinished"]')
      expect((all.element as HTMLInputElement).checked).toBe(false)
      expect((unfinished.element as HTMLInputElement).checked).toBe(false)
      expect(isDisabled(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))).toBe(true)

      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      expect(isDisabled(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))).toBe(true)

      await dialog(wrapper).get('[data-testid="dissociation-scope-unfinished"]').setValue(true)
      expect(isDisabled(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))).toBe(false)
    })

    it('dissociates with the chosen replacement and scope "unfinished"', async () => {
      const { calls, backend } = setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-dissociate"]'))

      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      await dialog(wrapper).get('[data-testid="dissociation-scope-unfinished"]').setValue(true)
      await click(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))

      const deletions = sent(calls, 'DELETE', `/api/teams/${ALPHA.id}/task-types/${BUG.id}`)
      expect(deletions.map((call) => call.body ?? {})).toEqual([
        {},
        { replacementTaskTypeId: FEATURE.id, scope: 'unfinished' },
      ])
      expect(backend.tasks.map((task) => task.typeId)).toEqual([FEATURE.id, BUG.id, BUG.id])
      expect(rowIds(wrapper)).toEqual([String(FEATURE.id)])
      expect(wrapper.find('[data-testid="dissociation-dialog"]').exists()).toBe(false)
    })

    it('dissociates with scope "all"', async () => {
      const { calls, backend } = setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-dissociate"]'))

      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      await dialog(wrapper).get('[data-testid="dissociation-scope-all"]').setValue(true)
      await click(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))

      expect(sent(calls, 'DELETE', `/api/teams/${ALPHA.id}/task-types/${BUG.id}`).at(-1)!.body).toEqual({
        replacementTaskTypeId: FEATURE.id,
        scope: 'all',
      })
      expect(backend.tasks.map((task) => task.typeId)).toEqual([FEATURE.id, FEATURE.id, BUG.id])
    })

    it('cancels the reassignment without dissociating', async () => {
      const { calls } = setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-dissociate"]'))

      await click(dialog(wrapper).get('[data-testid="dissociation-cancel"]'))

      expect(wrapper.find('[data-testid="dissociation-dialog"]').exists()).toBe(false)
      expect(sent(calls, 'DELETE', `/api/teams/${ALPHA.id}/task-types/${BUG.id}`)).toHaveLength(1)
      expect(rowIds(wrapper)).toEqual([String(BUG.id), String(FEATURE.id)])
    })

    it('shows the 422 refusal of a replacement dissociated meanwhile', async () => {
      const { backend } = setup(withTasks)
      const wrapper = await openTeam(ALPHA.id)
      await click(row(wrapper, BUG.id).get('[data-testid="team-task-type-dissociate"]'))
      await dialog(wrapper).get('[data-testid="dissociation-replacement"]').setValue(String(FEATURE.id))
      await dialog(wrapper).get('[data-testid="dissociation-scope-all"]').setValue(true)
      backend.associations = backend.associations.filter((a) => !(a.teamId === ALPHA.id && a.typeId === FEATURE.id))

      await click(dialog(wrapper).get('[data-testid="dissociation-confirm"]'))

      expect(errorText(wrapper)).toContain('is not associated with team "Alpha"')
      expect(backend.associations.some((a) => a.teamId === ALPHA.id && a.typeId === BUG.id)).toBe(true)
    })

    it('shows the 403 refusal of a dissociation when the developer is no longer a member', async () => {
      const { backend } = setup({ forbidden: [ALPHA.id] })
      const wrapper = await openTeam(ALPHA.id)

      await click(row(wrapper, FEATURE.id).get('[data-testid="team-task-type-dissociate"]'))

      expect(errorText(wrapper)).toContain(NOT_MEMBER_ERROR('Alpha'))
      expect(backend.associations.some((a) => a.teamId === ALPHA.id && a.typeId === FEATURE.id)).toBe(true)
    })
  })
})
