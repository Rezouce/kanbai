import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installTaskTypeBackend, type FakeTaskTypeBackend, type TaskTypeCall } from '../testing/fakeTaskTypeBackend'

/** What wrapper.get() returns. */
type Element_ = ReturnType<VueWrapper['get']>

/**
 * TASK 169: the "Types" screen manages the associations of the archived teams too. The backend
 * allows, on an archived team, changing the rules and dissociating; associating a new type stays
 * refused (TASK 022). API and fake backend: src/testing/fakeTaskTypeBackend.ts.
 *
 * DOM contract (in addition to TeamTaskTypes.spec.ts):
 * - `team-task-types-team` lists the teams of GET /api/teams?includeArchived=true; the option of
 *   an archived team carries data-archived="true" and its text says "archivée";
 * - once an archived team is chosen, a notice `team-task-types-archived` says it is archived;
 *   its rows (`team-task-type-row`) are shown with their rules (`team-task-type-save-rules`
 *   sends PATCH) and, for a member, `team-task-type-dissociate`; neither
 *   `team-task-type-candidates` nor `team-task-type-associate` is offered;
 * - global deletion of a type used by no task: no `task-type-deletion-replacement`, the confirm
 *   button is enabled and sends DELETE {confirmed: true}: the type is dissociated from every team,
 *   archived ones included, and nothing is associated instead.
 */

const BUG = { id: 1, name: 'Bug' }
const FEATURE = { id: 2, name: 'Feature' }
const SPIKE = { id: 3, name: 'Spike' }

const ALPHA = { id: 10, name: 'Alpha', archived: false }
const BRAVO = { id: 11, name: 'Bravo', archived: true }

const ALICE_ID = 1

function setup(overrides: Partial<FakeTaskTypeBackend> = {}) {
  return installTaskTypeBackend({
    types: [BUG, FEATURE, SPIKE],
    teams: [ALPHA, BRAVO],
    members: { [ALPHA.id]: [ALICE_ID], [BRAVO.id]: [ALICE_ID] },
    associations: [
      { teamId: ALPHA.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
      { teamId: BRAVO.id, typeId: BUG.id, requiredApprovals: 2, storyPointsRequired: true },
      { teamId: BRAVO.id, typeId: SPIKE.id, requiredApprovals: 1, storyPointsRequired: false },
    ],
    ...overrides,
  })
}

async function openTypes(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/types')
  await flushPromises()
  return wrapper
}

async function openTeam(teamId: number): Promise<VueWrapper> {
  const wrapper = await openTypes()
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

describe('écran Types — équipes archivées (TASK 169)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('offers the archived teams, marked as such', async () => {
    const { calls } = setup()
    const wrapper = await openTypes()

    expect(calls.some((call) => call.method === 'GET' && call.url === '/api/teams?includeArchived=true')).toBe(true)
    const options = wrapper.get('[data-testid="team-task-types-team"]').findAll('option').filter((option) => option.attributes('value'))
    expect(options.map((option) => option.attributes('value'))).toEqual([String(ALPHA.id), String(BRAVO.id)])
    const bravo = options[1]
    expect(bravo.attributes('data-archived')).toBe('true')
    expect(bravo.text()).toContain('Bravo')
    expect(bravo.text().toLowerCase()).toContain('archivée')
    expect(options[0].attributes('data-archived')).toBeUndefined()
    expect(options[0].text().toLowerCase()).not.toContain('archivée')
  })

  it('shows the associations of an archived team, signalled as archived, without offering a new association', async () => {
    setup()
    const wrapper = await openTeam(BRAVO.id)

    expect(wrapper.get('[data-testid="team-task-types-archived"]').text().toLowerCase()).toContain('archivée')
    expect(rowIds(wrapper)).toEqual([String(BUG.id), String(SPIKE.id)])
    expect((row(wrapper, SPIKE.id).get('[data-testid="team-task-type-approvals"]').element as HTMLInputElement).value).toBe('1')
    expect(row(wrapper, SPIKE.id).find('[data-testid="team-task-type-dissociate"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="team-task-type-candidates"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="team-task-type-associate"]').exists()).toBe(false)
  })

  it('does not signal an active team as archived', async () => {
    setup()
    const wrapper = await openTeam(ALPHA.id)

    expect(wrapper.find('[data-testid="team-task-types-archived"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="team-task-type-associate"]').exists()).toBe(true)
  })

  it('changes the rules of an association of an archived team', async () => {
    const { calls, backend } = setup()
    const wrapper = await openTeam(BRAVO.id)

    await row(wrapper, SPIKE.id).get('[data-testid="team-task-type-approvals"]').setValue('3')
    await click(row(wrapper, SPIKE.id).get('[data-testid="team-task-type-save-rules"]'))

    expect(sent(calls, 'PATCH', `/api/teams/${BRAVO.id}/task-types/${SPIKE.id}`).map((call) => call.body)).toEqual([
      { requiredApprovals: 3, storyPointsRequired: false },
    ])
    expect(backend.associations.find((a) => a.teamId === BRAVO.id && a.typeId === SPIKE.id)?.requiredApprovals).toBe(3)
  })

  it('dissociates a type from an archived team', async () => {
    const { calls, backend } = setup()
    const wrapper = await openTeam(BRAVO.id)

    await click(row(wrapper, SPIKE.id).get('[data-testid="team-task-type-dissociate"]'))

    expect(sent(calls, 'DELETE', `/api/teams/${BRAVO.id}/task-types/${SPIKE.id}`)).toHaveLength(1)
    expect(backend.associations.some((a) => a.teamId === BRAVO.id && a.typeId === SPIKE.id)).toBe(false)
    expect(rowIds(wrapper)).toEqual([String(BUG.id)])
    expect(wrapper.find('[data-testid="task-types-error"]').exists()).toBe(false)
  })

  it('deletes without replacement a type associated with an archived team but used by no task', async () => {
    const { calls, backend } = setup()
    const wrapper = await openTypes()

    await click(wrapper.get(`[data-testid="task-type-row"][data-task-type-id="${SPIKE.id}"] [data-testid="task-type-delete"]`))
    const dialog = wrapper.get('[data-testid="task-type-deletion-dialog"]')
    expect(dialog.findAll('[data-testid="task-type-deletion-team"]').map((team) => team.attributes('data-team-id'))).toEqual([
      String(BRAVO.id),
    ])
    expect(dialog.find('[data-testid="task-type-deletion-replacement"]').exists()).toBe(false)
    // No replacement announced: the notice only says the type will be dissociated.
    expect(dialog.get('[data-testid="task-type-deletion-dissociation"]').text().toLowerCase()).toContain('dissoci')
    expect(dialog.text().toLowerCase()).not.toContain('remplacement')
    expect(dialog.get('[data-testid="task-type-deletion-confirm"]').attributes('disabled')).toBeUndefined()

    await click(dialog.get('[data-testid="task-type-deletion-confirm"]'))

    expect(sent(calls, 'DELETE', `/api/task-types/${SPIKE.id}`).map((call) => call.body)).toEqual([{ confirmed: true }])
    expect(backend.types.find((type) => type.id === SPIKE.id)?.deleted).toBe(true)
    expect(backend.associations.some((a) => a.typeId === SPIKE.id)).toBe(false)
    // Nothing associated instead with the archived team.
    expect(backend.associations.filter((a) => a.teamId === BRAVO.id).map((a) => a.typeId)).toEqual([BUG.id])
    expect(wrapper.find('[data-testid="task-type-deletion-dialog"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="task-type-row"]').map((item) => item.attributes('data-task-type-id'))).toEqual([
      String(BUG.id),
      String(FEATURE.id),
    ])
  })
})
