import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend } from '../testing/fakeSprintStartBackend'

/**
 * TASK 099: from the backlog screen (/backlog), team selection, task selection by a bound and
 * preparation of the sprint, then the validations before the start (TASK 044, 045, 046, 049).
 * Fake API: src/testing/fakeSprintStartBackend.ts (team options, sprint-selection,
 * sprint-preparation, sprint-start-validation, see its contract) on top of fakeBacklogBackend
 * and fakeAccountBackend. Starting the sprint itself (POST /api/teams/{id}/sprints) is TASK 100.
 *
 * DOM contract (inside data-testid="view-backlog"; the step components are mounted as they are,
 * so their own test ids apply):
 * - a button `sprint-start-open` ("Démarrer un sprint") opens the sprint start; the team
 *   dropdown (SprintTeamSelect, `sprint-team-select`) is then shown with the options of
 *   GET /api/sprints/team-options (developer's teams first, teams with an active sprint
 *   disabled) and NO team chosen, even though a team is selected in the header;
 * - choosing a team shows the task selection (SprintTaskSelection: rows `sprint-task-{id}` with
 *   `data-selected`, `sprint-selection-continue`) over the WHOLE backlog of the chosen team, without
 *   the filters of the backlog screen, Done tasks excluded. Nothing is selected until a task is
 *   clicked; a click on a task selects the tasks from the top down to it, stopping before the
 *   first task not Ready for work; continuing needs at least one selected task;
 * - continuing shows the preparation (SprintPreparation: inputs `planned-{id}` prefilled with the
 *   estimate, `planned-error-{id}` when a value exceeds the estimate (continue disabled),
 *   `sprint-planned-total`, `sprint-preparation-back`, `sprint-preparation-continue`). Back returns
 *   to the selection; the values entered are kept when the preparation is shown again;
 * - continuing from the preparation shows the validations (SprintStartValidation: warning
 *   `sprint-missing-sp-warning` listing the tasks without story points, confirmation
 *   `sprint-missing-sp-confirm`, button `sprint-start` disabled until confirmed).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }

/**
 * Alpha (top first): 201 R 3sp, 202 R 5sp, 203 Done, 204 R no sp, 205 not ready, 206 R 2sp.
 * Beta: 301 not ready, 302 R.
 */
function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  const backlogs = {
    [ALPHA.id]: [
      backlogTask(201, ALPHA, { title: 'Login page', backlogPosition: 0, readyForWork: true, storyPoints: 3 }),
      backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
      backlogTask(203, ALPHA, { title: 'Old done task', backlogPosition: 20, readyForWork: true, storyPoints: 1, status: 'done' }),
      backlogTask(204, ALPHA, { title: 'Logout link', backlogPosition: 30, readyForWork: true, storyPoints: null }),
      backlogTask(205, ALPHA, { title: 'Not ready yet', backlogPosition: 40, readyForWork: false, storyPoints: 8 }),
      backlogTask(206, ALPHA, { title: 'After the gap', backlogPosition: 50, readyForWork: true, storyPoints: 2 }),
    ],
    [BETA.id]: [
      backlogTask(301, BETA, { title: 'Beta not ready', backlogPosition: 0, readyForWork: false }),
      backlogTask(302, BETA, { title: 'Beta ready', backlogPosition: 10, readyForWork: true, storyPoints: 1 }),
    ],
  }
  installBacklogBackend({ teams: [ALPHA, BETA], backlogs })
  return installSprintStartBackend({
    teams: [ALPHA, BETA, { id: 3, name: 'Équipe Gamma' }, { id: 4, name: 'Équipe Delta' }],
    teamOptions: [
      { id: BETA.id, name: BETA.name, member: true, hasActiveSprint: false },
      { id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: false },
      { id: 3, name: 'Équipe Gamma', member: false, hasActiveSprint: false },
      { id: 4, name: 'Équipe Delta', member: false, hasActiveSprint: true },
    ],
    backlogs,
  })
}

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

async function openBacklog(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  return wrapper
}

function view(wrapper: VueWrapper): DOMWrapper<Element> {
  return wrapper.find('[data-testid="view-backlog"]')
}

async function openSprintStart(wrapper: VueWrapper): Promise<void> {
  const button = view(wrapper).find('[data-testid="sprint-start-open"]')
  expect(button.exists()).toBe(true)
  await button.trigger('click')
  await settle()
}

async function chooseTeam(wrapper: VueWrapper, teamId: number): Promise<void> {
  await view(wrapper).find('select[data-testid="sprint-team-select"]').setValue(String(teamId))
  await settle()
}

function selectionRows(wrapper: VueWrapper) {
  return view(wrapper).findAll('[data-testid^="sprint-task-"]')
}

function selectionIds(wrapper: VueWrapper): number[] {
  return selectionRows(wrapper).map((row) => Number(row.attributes('data-testid')!.replace('sprint-task-', '')))
}

function selectedIds(wrapper: VueWrapper): number[] {
  return selectionRows(wrapper)
    .filter((row) => row.attributes('data-selected') === 'true')
    .map((row) => Number(row.attributes('data-testid')!.replace('sprint-task-', '')))
}

async function clickTask(wrapper: VueWrapper, taskId: number): Promise<void> {
  await view(wrapper).find(`[data-testid="sprint-task-${taskId}"]`).trigger('click')
  await settle()
}

function continueButton(wrapper: VueWrapper): DOMWrapper<Element> {
  return view(wrapper).find('[data-testid="sprint-selection-continue"]')
}

async function continueToPreparation(wrapper: VueWrapper): Promise<void> {
  await continueButton(wrapper).trigger('click')
  await settle()
}

function plannedInput(wrapper: VueWrapper, taskId: number): DOMWrapper<HTMLInputElement> {
  return view(wrapper).find<HTMLInputElement>(`[data-testid="planned-${taskId}"]`)
}

describe('BacklogView: starting a sprint (TASK 099)', () => {
  describe('team selection', () => {
    it('offers a « Démarrer un sprint » button on the backlog, the dropdown being shown only once opened', async () => {
      setup()
      const wrapper = await openBacklog()

      const button = view(wrapper).find('[data-testid="sprint-start-open"]')
      expect(button.exists()).toBe(true)
      expect(button.text()).toContain('Démarrer un sprint')
      expect(view(wrapper).find('[data-testid="sprint-team-select"]').exists()).toBe(false)

      await openSprintStart(wrapper)

      expect(view(wrapper).find('select[data-testid="sprint-team-select"]').exists()).toBe(true)
    })

    it('lists every active team of the API, the developer’s teams first, without any team chosen', async () => {
      const { calls } = setup()
      const wrapper = await openBacklog()

      await openSprintStart(wrapper)

      expect(calls.some((call) => call.method === 'GET' && call.url === '/api/sprints/team-options')).toBe(true)
      const select = view(wrapper).find<HTMLSelectElement>('select[data-testid="sprint-team-select"]')
      const teamOptions = select.findAll('option').filter((option) => option.attributes('value') !== '')
      expect(teamOptions.map((option) => option.text())).toEqual([
        'Équipe Beta',
        'Équipe Alpha',
        'Équipe Gamma',
        'Équipe Delta (sprint en cours)',
      ])
      expect(select.findAll('optgroup')[0].attributes('label')).toBe('Mes équipes')
      // The header team (Alpha) is not pre-selected.
      expect(select.element.value).toBe('')
      expect(selectionRows(wrapper)).toHaveLength(0)
      expect(calls.filter((call) => call.method === 'POST')).toEqual([])
    })

    it('disables a team that already has an active sprint', async () => {
      setup()
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)

      const delta = view(wrapper).find('select[data-testid="sprint-team-select"] option[value="4"]')
      expect(delta.attributes('disabled')).toBeDefined()
    })
  })

  describe('task selection by a bound', () => {
    it('shows the backlog of the chosen team, Done tasks excluded, nothing selected', async () => {
      setup()
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)

      await chooseTeam(wrapper, ALPHA.id)

      expect(selectionIds(wrapper)).toEqual([201, 202, 204, 205, 206])
      expect(selectedIds(wrapper)).toEqual([])
      expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
    })

    it('uses the team chosen in the dropdown, not the header team', async () => {
      setup()
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)

      await chooseTeam(wrapper, BETA.id)

      expect(selectionIds(wrapper)).toEqual([301, 302])
    })

    it('ignores the filters of the backlog screen: Done tasks stay excluded', async () => {
      setup()
      const wrapper = await openBacklog()
      await view(wrapper).find('[data-testid="backlog-include-done"]').setValue(true)
      await settle()
      await openSprintStart(wrapper)

      await chooseTeam(wrapper, ALPHA.id)

      expect(selectionIds(wrapper)).toEqual([201, 202, 204, 205, 206])
    })

    it('selects the clicked task and the eligible tasks above it, skipping Done tasks', async () => {
      setup()
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)
      await chooseTeam(wrapper, ALPHA.id)

      await clickTask(wrapper, 204)
      expect(selectedIds(wrapper)).toEqual([201, 202, 204])

      await clickTask(wrapper, 202)
      expect(selectedIds(wrapper)).toEqual([201, 202])
      expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
    })

    it('stops the selection before the first task not Ready for work', async () => {
      setup()
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)
      await chooseTeam(wrapper, ALPHA.id)

      await clickTask(wrapper, 206)

      expect(selectedIds(wrapper)).toEqual([201, 202, 204])
    })

    it('cannot continue when nothing is selected (the first task is not Ready for work)', async () => {
      const { calls } = setup()
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)
      await chooseTeam(wrapper, BETA.id)

      await clickTask(wrapper, 302)

      expect(selectedIds(wrapper)).toEqual([])
      expect(continueButton(wrapper).attributes('disabled')).toBeDefined()
      await continueButton(wrapper).trigger('click')
      await settle()
      expect(view(wrapper).find('[data-testid="sprint-preparation-continue"]').exists()).toBe(false)
      expect(calls.some((call) => call.url.endsWith('/sprint-preparation'))).toBe(false)
    })
  })

  describe('preparation', () => {
    async function prepared(): Promise<VueWrapper> {
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)
      await chooseTeam(wrapper, ALPHA.id)
      await clickTask(wrapper, 204)
      await continueToPreparation(wrapper)
      return wrapper
    }

    it('lists the selected tasks with their planned story points prefilled with the estimate and the total', async () => {
      setup()
      const wrapper = await prepared()

      expect(plannedInput(wrapper, 201).element.value).toBe('3')
      expect(plannedInput(wrapper, 202).element.value).toBe('5')
      expect(plannedInput(wrapper, 204).element.value).toBe('')
      expect(plannedInput(wrapper, 206).exists()).toBe(false)
      expect(plannedInput(wrapper, 203).exists()).toBe(false)
      expect(view(wrapper).find('[data-testid="sprint-planned-total"]').text()).toContain('8')
    })

    it('refuses a planned value above the estimate and updates the total', async () => {
      setup()
      const wrapper = await prepared()
      const proceed = () => view(wrapper).find('[data-testid="sprint-preparation-continue"]')

      await plannedInput(wrapper, 201).setValue('7')
      await settle()
      expect(view(wrapper).find('[data-testid="planned-error-201"]').attributes('data-violation')).toBe('exceeds_estimate')
      expect(proceed().attributes('disabled')).toBeDefined()

      await plannedInput(wrapper, 201).setValue('2')
      await settle()
      expect(view(wrapper).find('[data-testid="planned-error-201"]').exists()).toBe(false)
      expect(view(wrapper).find('[data-testid="sprint-planned-total"]').text()).toContain('7')
      expect(proceed().attributes('disabled')).toBeUndefined()
    })

    it('goes back to the selection and keeps the values entered', async () => {
      setup()
      const wrapper = await prepared()
      await plannedInput(wrapper, 201).setValue('2')
      await plannedInput(wrapper, 202).setValue('4.5')
      await settle()

      await view(wrapper).find('[data-testid="sprint-preparation-back"]').trigger('click')
      await settle()

      expect(selectionIds(wrapper)).toEqual([201, 202, 204, 205, 206])
      expect(plannedInput(wrapper, 201).exists()).toBe(false)

      await clickTask(wrapper, 204)
      await continueToPreparation(wrapper)

      expect(plannedInput(wrapper, 201).element.value).toBe('2')
      expect(plannedInput(wrapper, 202).element.value).toBe('4.5')
      expect(plannedInput(wrapper, 204).element.value).toBe('')
      expect(view(wrapper).find('[data-testid="sprint-planned-total"]').text()).toContain('6.5')
    })

    it('TASK 164: going back keeps the bound and the selection active, and continuing is available without a new click', async () => {
      const { calls } = setup()
      const wrapper = await prepared()
      await plannedInput(wrapper, 201).setValue('2')
      await settle()
      const selectionCalls = () => calls.filter((call) => call.method === 'POST' && call.url.endsWith('/sprint-selection')).length
      const before = selectionCalls()

      await view(wrapper).find('[data-testid="sprint-preparation-back"]').trigger('click')
      await settle()

      expect(selectedIds(wrapper)).toEqual([201, 202, 204])
      expect(continueButton(wrapper).attributes('disabled')).toBeUndefined()
      expect(continueButton(wrapper).text()).toContain('3')

      await continueToPreparation(wrapper)

      expect(selectionCalls()).toBe(before)
      expect(plannedInput(wrapper, 201).element.value).toBe('2')
      expect(plannedInput(wrapper, 204).exists()).toBe(true)
      expect(plannedInput(wrapper, 206).exists()).toBe(false)
      const preparations = calls.filter((call) => call.method === 'POST' && call.url.endsWith('/sprint-preparation'))
      expect(JSON.stringify(preparations[preparations.length - 1].body)).toContain('"boundTaskId":204')
    })
  })

  describe('validations before the start', () => {
    async function validating(): Promise<VueWrapper> {
      const wrapper = await openBacklog()
      await openSprintStart(wrapper)
      await chooseTeam(wrapper, ALPHA.id)
      await clickTask(wrapper, 204)
      await continueToPreparation(wrapper)
      await plannedInput(wrapper, 201).setValue('2')
      await settle()
      await view(wrapper).find('[data-testid="sprint-preparation-continue"]').trigger('click')
      await settle()
      return wrapper
    }

    it('warns about the tasks without story points and requires a confirmation', async () => {
      const { calls } = setup()
      const wrapper = await validating()

      const warning = view(wrapper).find('[data-testid="sprint-missing-sp-warning"]')
      expect(warning.exists()).toBe(true)
      expect(warning.text()).toContain('Logout link')
      expect(warning.text()).not.toContain('Login page')
      expect(warning.text()).not.toContain('Signup page')

      const start = view(wrapper).find('[data-testid="sprint-start"]')
      expect(start.attributes('disabled')).toBeDefined()

      await view(wrapper).find('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
      await settle()
      expect(view(wrapper).find('[data-testid="sprint-start"]').attributes('disabled')).toBeUndefined()

      // Reaching the validations never starts the sprint by itself.
      expect(calls.some((call) => call.method === 'POST' && /\/api\/teams\/\d+\/sprints$/.test(call.url))).toBe(false)
    })

    it('shows the planned values entered in the preparation', async () => {
      setup()
      const wrapper = await validating()

      expect(view(wrapper).find('[data-testid="start-item-201"]').text()).toContain('2')
      expect(view(wrapper).find('[data-testid="start-item-202"]').text()).toContain('5')
      expect(view(wrapper).find('[data-testid="start-item-204"]').exists()).toBe(true)
      expect(view(wrapper).find('[data-testid="start-item-206"]').exists()).toBe(false)
    })
  })
})
