import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeAccountBackend, type FakeTeam, type RecordedCall } from '../testing/fakeAccountBackend'
import { installProjectBackend } from '../testing/fakeProjectBackend'
import { backlogTask, installTaskCreationBackend } from '../testing/fakeTaskCreationBackend'
import { installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { installTaskTeamChangeBackend } from '../testing/fakeTaskTeamChangeBackend'

/**
 * TASK 090: changing the team of a task from the task detail page (/tasks/:id).
 *
 * API used (TASK 032, see tests/Functional/TaskTeamChange/TaskTeamChangeApiTest.php and
 * TaskTeamChangeJourneyTest.php):
 * - GET /api/tasks/{id}: "actions.changeTeam" is false for a task in an active sprint (or archived);
 * - GET /api/teams: the active teams; GET /api/teams/{id}/task-types: the types associated with a team;
 * - POST /api/tasks/{id}/team {"teamId", "typeId"?} -> 200 the task JSON (no detail-only keys:
 *   actions, approvals...), 409 {"error"} active sprint, 422 {"error"} invalid team / type.
 * Fake API: fakeTaskTeamChangeBackend on top of fakeTaskBackend, fakeTaskCreationBackend (types,
 * associations, backlogs) and fakeAccountBackend.
 *
 * UI contract:
 * - `action-change-team` (« Change team », shown when actions.changeTeam) opens the dialog
 *   `change-team-dialog`; nothing is sent when it opens. Absent when actions.changeTeam is false.
 * - `change-team-team`: <select> of the ACTIVE teams (GET /api/teams) other than the current team
 *   of the task, option value = team id (an empty placeholder option is allowed).
 * - `change-team-type`: <select> of the types associated with the chosen team
 *   (GET /api/teams/{id}/task-types), option value = type id (an empty placeholder option is
 *   allowed). When the current type of the task is NOT associated with the chosen team, a type of
 *   that list must be chosen: until then `change-team-submit` sends nothing (disabled or refused
 *   client-side). When the current type is associated, no type is required: the current type is kept.
 * - `change-team-submit` sends POST /api/tasks/{id}/team once, {teamId, typeId} where typeId is the
 *   chosen type, or absent / null / the current type id when no type was required.
 * - `change-team-cancel` closes the dialog without sending anything.
 * - Success: the dialog closes; the detail shows the new team (`task-detail-team`) and type
 *   (`task-detail-type`), the project is unchanged; no [role="alert"]. The task left the backlog of
 *   its old team and is first in the backlog of the new team (/backlog, `backlog-task` rows).
 * - Refusal (409 / 422): the message of the API in a [role="alert"]; the detail keeps the old team.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }
const GAMMA: FakeTeam = { id: 4, name: 'Équipe Gamma', archived: false }
const LEGACY: FakeTeam = { id: 3, name: 'Équipe Legacy', archived: true }

const FEATURE = { id: 50, name: 'Feature' }
const BUG = { id: 51, name: 'Bug' }
const SPIKE = { id: 52, name: 'Spike' }
const STORY = { id: 53, name: 'Story' }

const TASK_ID = 7
const ACTIVE_SPRINT_ERROR = `Task "Task ${TASK_ID}" is in an active sprint: it is locked until the sprint is closed.`

interface Setup {
  account: FakeAccountBackend
  calls: () => RecordedCall[]
  changeCalls: RecordedCall[]
}

/**
 * Task 7: team Alpha, type Feature, project "Kanbai project", position 0 in the Alpha backlog
 * (with task 100). Beta accepts Feature and Story (Beta backlog: 200 at 5, 201 at 9); Gamma accepts
 * Spike and Story only; Legacy (archived) accepts Feature.
 */
function setup(options: { changeTeam?: boolean; activeSprint?: boolean; selectedTeamId?: number | null } = {}): Setup {
  const { backend: account, calls: accountCalls } = installAccountBackend({
    teams: [ALPHA, BETA, LEGACY, GAMMA],
    selectedTeamId: options.selectedTeamId ?? ALPHA.id,
  })
  installProjectBackend()
  const { backend: creation, calls: creationCalls } = installTaskCreationBackend({
    teams: [ALPHA, BETA, LEGACY, GAMMA],
    types: [FEATURE, BUG, SPIKE, STORY],
    associations: {
      [ALPHA.id]: [FEATURE.id, BUG.id],
      [BETA.id]: [FEATURE.id, STORY.id],
      [GAMMA.id]: [SPIKE.id, STORY.id],
      [LEGACY.id]: [FEATURE.id],
    },
    backlogs: {
      [ALPHA.id]: [
        backlogTask(TASK_ID, ALPHA, { title: `Task ${TASK_ID}`, backlogPosition: 0, project: { id: 30, name: 'Kanbai project' } }),
        backlogTask(100, ALPHA, { title: 'Alpha other task', backlogPosition: 3 }),
      ],
      [BETA.id]: [
        backlogTask(200, BETA, { title: 'Beta first task', backlogPosition: 5 }),
        backlogTask(201, BETA, { title: 'Beta second task', backlogPosition: 9 }),
      ],
      [GAMMA.id]: [],
    },
  })
  const { backend: tasks, calls: taskCalls } = installTaskBackend({
    details: {
      [TASK_ID]: taskDetail(TASK_ID, {
        team: { id: ALPHA.id, name: ALPHA.name },
        type: { ...FEATURE },
        actions: noActions({ edit: true, changeTeam: options.changeTeam ?? true }),
      }),
    },
  })
  const { calls: changeCalls } = installTaskTeamChangeBackend(tasks, creation, {
    activeSprintTaskIds: options.activeSprint ? [TASK_ID] : [],
  })

  return { account, calls: () => [...accountCalls, ...creationCalls, ...taskCalls, ...changeCalls], changeCalls }
}

const mounted: VueWrapper[] = []

async function open(path = `/tasks/${TASK_ID}`): Promise<VueWrapper> {
  const { wrapper } = await mountApp(path)
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

async function openDialog(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="action-change-team"]').trigger('click')
  await flushPromises()
  expect(wrapper.find('[data-testid="change-team-dialog"]').exists()).toBe(true)
}

function dialogField(wrapper: VueWrapper, testId: string) {
  return wrapper.get(`[data-testid="change-team-dialog"] [data-testid="${testId}"]`)
}

function optionValues(wrapper: VueWrapper, testId: string): number[] {
  return dialogField(wrapper, testId)
    .findAll('option')
    .map((option) => (option.element as HTMLOptionElement).value)
    .filter((value) => value !== '')
    .map(Number)
}

async function chooseTeam(wrapper: VueWrapper, team: FakeTeam): Promise<void> {
  await dialogField(wrapper, 'change-team-team').setValue(String(team.id))
  await flushPromises()
}

async function chooseType(wrapper: VueWrapper, type: { id: number }): Promise<void> {
  await dialogField(wrapper, 'change-team-type').setValue(String(type.id))
  await flushPromises()
}

async function submit(wrapper: VueWrapper): Promise<void> {
  await dialogField(wrapper, 'change-team-submit').trigger('click')
  await flushPromises()
}

function backlogIds(wrapper: VueWrapper): number[] {
  return wrapper.findAll('[data-testid="backlog-task"]').map((row) => Number(row.attributes('data-task-id')))
}

describe('changing the team of a task from its detail page (TASK 090)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    while (mounted.length > 0) {
      mounted.pop()!.unmount()
    }
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('availability', () => {
    it('offers "Change team" for a task of the backlog and sends nothing when the dialog opens', async () => {
      const { changeCalls } = setup()
      const wrapper = await open()

      expect(wrapper.get('[data-testid="action-change-team"]').attributes('disabled')).toBeUndefined()
      await openDialog(wrapper)

      expect(changeCalls).toEqual([])
    })

    it('does not offer "Change team" for a task in an active sprint', async () => {
      const { changeCalls } = setup({ changeTeam: false, activeSprint: true })
      const wrapper = await open()

      expect(wrapper.get('[data-testid="task-detail-team"]').text()).toBe(ALPHA.name)
      expect(wrapper.find('[data-testid="action-change-team"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="change-team-dialog"]').exists()).toBe(false)
      expect(changeCalls).toEqual([])
    })
  })

  describe('the dialog', () => {
    it('offers the active teams other than the current one', async () => {
      setup()
      const wrapper = await open()
      await openDialog(wrapper)

      expect(optionValues(wrapper, 'change-team-team').sort()).toEqual([BETA.id, GAMMA.id].sort())
      const text = dialogField(wrapper, 'change-team-team').text()
      expect(text).toContain(BETA.name)
      expect(text).toContain(GAMMA.name)
      expect(text).not.toContain(LEGACY.name)
    })

    it('closes on cancel without sending anything', async () => {
      const { changeCalls } = setup()
      const wrapper = await open()
      await openDialog(wrapper)
      await chooseTeam(wrapper, BETA)

      await dialogField(wrapper, 'change-team-cancel').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="change-team-dialog"]').exists()).toBe(false)
      expect(changeCalls).toEqual([])
      expect(wrapper.get('[data-testid="task-detail-team"]').text()).toBe(ALPHA.name)
    })
  })

  describe('moving a task of the backlog', () => {
    it('moves the task to a team accepting its type, keeping the type and the project', async () => {
      const { changeCalls } = setup()
      const wrapper = await open()
      await openDialog(wrapper)
      await chooseTeam(wrapper, BETA)

      await submit(wrapper)

      expect(changeCalls.map((call) => `${call.method} ${call.url}`)).toEqual([`POST /api/tasks/${TASK_ID}/team`])
      const body = changeCalls[0].body as { teamId: unknown; typeId?: unknown }
      expect(body.teamId).toBe(BETA.id)
      expect([undefined, null, FEATURE.id]).toContain(body.typeId)

      expect(wrapper.find('[data-testid="change-team-dialog"]').exists()).toBe(false)
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-team"]').text()).toBe(BETA.name)
      expect(wrapper.get('[data-testid="task-detail-type"]').text()).toBe(FEATURE.name)
      expect(wrapper.get('[data-testid="task-detail-project"]').text()).toBe('Kanbai project')
    })

    it('requires a type of the new team when the current type is not associated with it', async () => {
      const { changeCalls } = setup()
      const wrapper = await open()
      await openDialog(wrapper)
      await chooseTeam(wrapper, GAMMA)

      // Only the types of Gamma are offered.
      expect(optionValues(wrapper, 'change-team-type').sort()).toEqual([SPIKE.id, STORY.id].sort())
      const typeText = dialogField(wrapper, 'change-team-type').text()
      expect(typeText).not.toContain(FEATURE.name)
      expect(typeText).not.toContain(BUG.name)

      // No type chosen yet: nothing is sent.
      await submit(wrapper)
      expect(changeCalls).toEqual([])
      expect(wrapper.find('[data-testid="change-team-dialog"]').exists()).toBe(true)

      await chooseType(wrapper, STORY)
      await submit(wrapper)

      expect(changeCalls.map((call) => call.body)).toEqual([{ teamId: GAMMA.id, typeId: STORY.id }])
      expect(wrapper.find('[data-testid="change-team-dialog"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-team"]').text()).toBe(GAMMA.name)
      expect(wrapper.get('[data-testid="task-detail-type"]').text()).toBe(STORY.name)
      expect(wrapper.get('[data-testid="task-detail-project"]').text()).toBe('Kanbai project')
    })

    it('offers the types of the newly chosen team when the team changes in the dialog', async () => {
      setup()
      const wrapper = await open()
      await openDialog(wrapper)
      await chooseTeam(wrapper, GAMMA)
      expect(optionValues(wrapper, 'change-team-type').sort()).toEqual([SPIKE.id, STORY.id].sort())

      await chooseTeam(wrapper, BETA)

      const typeSelect = wrapper.find('[data-testid="change-team-dialog"] [data-testid="change-team-type"]')
      if (typeSelect.exists()) {
        const offered = typeSelect
          .findAll('option')
          .map((option) => (option.element as HTMLOptionElement).value)
          .filter((value) => value !== '')
          .map(Number)
        expect(offered.sort()).toEqual([FEATURE.id, STORY.id].sort())
      }
    })

    it('removes the task from the old backlog and puts it first in the backlog of the new team', async () => {
      const { account } = setup()
      const detailPage = await open()
      await openDialog(detailPage)
      await chooseTeam(detailPage, BETA)
      await submit(detailPage)
      expect(detailPage.get('[data-testid="task-detail-team"]').text()).toBe(BETA.name)

      account.selectedTeamId = ALPHA.id
      const alphaBacklog = await open('/backlog')
      expect(backlogIds(alphaBacklog)).toEqual([100])

      account.selectedTeamId = BETA.id
      const betaBacklog = await open('/backlog')
      expect(backlogIds(betaBacklog)).toEqual([TASK_ID, 200, 201])
    })
  })

  describe('refusals of the API', () => {
    it('shows the refusal of a task that entered an active sprint meanwhile and keeps the old team', async () => {
      const { changeCalls } = setup({ changeTeam: true, activeSprint: true })
      const wrapper = await open()
      await openDialog(wrapper)
      await chooseTeam(wrapper, BETA)

      await submit(wrapper)

      expect(changeCalls).toHaveLength(1)
      const alert = wrapper.find('[role="alert"]')
      expect(alert.exists()).toBe(true)
      expect(alert.text()).toContain(ACTIVE_SPRINT_ERROR)
      expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="task-detail-team"]').text()).toBe(ALPHA.name)
    })
  })
})
