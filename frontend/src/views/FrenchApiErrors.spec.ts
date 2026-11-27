import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { ALPHA as KANBAN_TEAM, installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'
import { installSprintStartBackend } from '../testing/fakeSprintStartBackend'
import { installSprintClosingBackend, type FakeActiveSprint } from '../testing/fakeSprintClosingBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend } from '../testing/fakeBlockingBackend'

/** The view on screen: the backlog, or the sprint closing page it leads to. */
const SHOWN_VIEW = '[data-testid="view-backlog"], [data-testid="view-sprint-closing"]'

/**
 * TASK 188: a refusal of the server is shown in French in the backlog and the Kanban, from its
 * machine code (`code`, or `violation` for the addition to the active sprint), with the task title
 * when the screen knows it; the English message of the server is only a fallback (unknown code).
 * One refusal per action: addition to the sprint, backlog move, sprint start (preparation and
 * real start), sprint closing, status change from a Kanban card.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

type Json = Record<string, unknown>

interface Rule {
  method: string
  path: string
  status: number
  body: Json
}

/** Answers the matching requests with the given refusal; the others reach the fake backends. */
function refuse(...rules: Rule[]): void {
  const previous = globalThis.fetch
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      const rule = rules.find((r) => r.method === method && r.path === path)
      if (rule !== undefined) {
        return new Response(JSON.stringify(rule.body), { status: rule.status, headers: { 'Content-Type': 'application/json' } })
      }
      return previous(input, init)
    }),
  )
}

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
  window.history.replaceState(null, '', '/')
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

async function open(path: string): Promise<VueWrapper> {
  const { wrapper } = await mountApp(path)
  mounted.push(wrapper)
  await settle()
  return wrapper
}

function find(wrapper: VueWrapper, testId: string): DOMWrapper<Element> {
  return wrapper.find(SHOWN_VIEW).find(`[data-testid="${testId}"]`)
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  const element = find(wrapper, testId)
  expect(element.exists(), testId).toBe(true)
  await element.trigger('click')
  await settle()
}

function backlogs(): Record<number, Json[]> {
  return {
    [ALPHA.id]: [
      backlogTask(201, ALPHA, { title: 'Login page', backlogPosition: 0, readyForWork: true, storyPoints: 6 }),
      backlogTask(202, ALPHA, { title: 'Signup page', backlogPosition: 10, readyForWork: true, storyPoints: 5 }),
    ],
  }
}

function setupBacklog(hasActiveSprint: boolean, additionRefusals: Record<number, { error: string; violation: string }> = {}): void {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const shared = backlogs()
  installBacklogBackend({ teams: [ALPHA], backlogs: shared })
  installSprintStartBackend({
    teams: [ALPHA],
    teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint }],
    backlogs: shared,
    additionRefusals,
  })
}

describe('Backlog: refusals of the server in French (TASK 188)', () => {
  it('addition to the active sprint: the violation is translated with the task title', async () => {
    setupBacklog(true, { 202: { error: 'Task 202 is blocked: it cannot be added to the sprint.', violation: 'blocked' } })
    const wrapper = await open('/backlog')

    const row = wrapper.find('[data-testid="view-backlog"] [data-testid="backlog-task"][data-task-id="202"]')
    await row.get('[data-testid="backlog-add-to-sprint"]').trigger('click')
    await settle()

    const error = find(wrapper, 'backlog-sprint-add-error')
    expect(error.text()).toBe('La tâche « Signup page » est bloquée : elle ne peut pas être ajoutée au sprint.')
    expect(error.text()).not.toContain('Task 202')
  })

  it('backlog move: the lock of an active sprint is translated with the task title', async () => {
    setupBacklog(false)
    const wrapper = await open('/backlog')
    refuse({
      method: 'PUT',
      path: '/api/tasks/202/backlog-position',
      status: 409,
      body: { error: 'Task "Signup page" is in an active sprint: it is locked until the sprint is closed.', code: 'task_locked_in_active_sprint' },
    })

    const row = wrapper.find('[data-testid="view-backlog"] [data-testid="backlog-task"][data-task-id="202"]')
    await row.get('[data-testid="backlog-task-menu-button"]').trigger('click')
    await settle()
    await click(wrapper, 'backlog-move-top')

    expect(find(wrapper, 'backlog-move-error').text()).toBe(
      "La tâche « Signup page » est dans un sprint actif : elle est verrouillée jusqu'à la clôture du sprint.",
    )
  })

  it('backlog move: an unknown code keeps the message of the server', async () => {
    setupBacklog(false)
    const wrapper = await open('/backlog')
    refuse({ method: 'PUT', path: '/api/tasks/202/backlog-position', status: 409, body: { error: 'Something new happened.', code: 'brand_new_code' } })

    const row = wrapper.find('[data-testid="view-backlog"] [data-testid="backlog-task"][data-task-id="202"]')
    await row.get('[data-testid="backlog-task-menu-button"]').trigger('click')
    await settle()
    await click(wrapper, 'backlog-move-top')

    expect(find(wrapper, 'backlog-move-error').text()).toBe('Something new happened.')
  })

  async function toPreparation(): Promise<VueWrapper> {
    const wrapper = await open('/backlog')
    await click(wrapper, 'sprint-start-open')
    await find(wrapper, 'sprint-team-select').setValue(String(ALPHA.id))
    await settle()
    await click(wrapper, 'sprint-task-202')
    return wrapper
  }

  const ACTIVE_SPRINT = { error: 'Team "Équipe Alpha" already has an active sprint: close it first.', code: 'team_has_active_sprint' }

  it('sprint start: a refused preparation is translated', async () => {
    setupBacklog(false)
    const wrapper = await toPreparation()
    refuse({ method: 'POST', path: `/api/teams/${ALPHA.id}/sprint-preparation`, status: 409, body: ACTIVE_SPRINT })

    await click(wrapper, 'sprint-selection-continue')

    expect(find(wrapper, 'sprint-start-error').text()).toBe("L'équipe a déjà un sprint actif : clôturez-le d'abord.")
  })

  it('sprint start: a refused start is translated in the confirmation prompt', async () => {
    setupBacklog(false)
    const wrapper = await toPreparation()
    await click(wrapper, 'sprint-selection-continue')
    await click(wrapper, 'sprint-preparation-continue')
    refuse({ method: 'POST', path: `/api/teams/${ALPHA.id}/sprints`, status: 409, body: ACTIVE_SPRINT })

    await click(wrapper, 'sprint-start')
    await click(wrapper, 'confirm-dialog-confirm')

    const dialog = find(wrapper, 'confirm-dialog')
    expect(dialog.exists()).toBe(true)
    expect(dialog.get('[data-testid="confirmed-action-error"]').text()).toBe("L'équipe a déjà un sprint actif : clôturez-le d'abord.")
  })

  it('sprint closing: a refused check is translated', async () => {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    const sprint: FakeActiveSprint = {
      id: 40,
      number: 6,
      name: 'Sprint 6 - Équipe Alpha',
      startedAt: '2026-10-27T08:00:00.000+00:00',
      items: [
        {
          task: backlogTask(201, ALPHA, { title: 'Login page', status: 'in_progress', storyPoints: 5, inActiveSprint: true, readyForWork: true }),
          plannedStoryPoints: 3,
          initialTotalStoryPoints: 5,
          addedAfterStart: false,
        },
      ],
    }
    const shared: Record<number, Json[]> = { [ALPHA.id]: [{ ...sprint.items[0].task, backlogPosition: 0 }] }
    installBacklogBackend({ teams: [ALPHA], backlogs: shared })
    installSprintStartBackend({
      teams: [ALPHA],
      teamOptions: [{ id: ALPHA.id, name: ALPHA.name, member: true, hasActiveSprint: true }],
      backlogs: shared,
    })
    installSprintClosingBackend({ teams: [ALPHA], activeSprints: { [ALPHA.id]: sprint }, closedSprints: {} })
    const wrapper = await open('/backlog')
    await click(wrapper, 'sprint-close-open')
    refuse({
      method: 'POST',
      path: `/api/teams/${ALPHA.id}/active-sprint/closing-validation`,
      status: 409,
      body: { error: 'Team "Équipe Alpha" has no active sprint.', code: 'no_active_sprint' },
    })

    // Each edit is checked by the server.
    await find(wrapper, 'closing-done-201').setValue('3')
    await settle()

    expect(find(wrapper, 'sprint-closing-error').text()).toBe("L'équipe n'a pas de sprint actif.")
  })
})

describe('Kanban: a refused status change in French (TASK 188)', () => {
  const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

  it('translates the refusal with the task title', async () => {
    const task = taskDetail(8, {
      title: 'Running work',
      team: KANBAN_TEAM,
      status: 'in_progress',
      blocked: false,
      assignees: [CAROL],
      backlogPosition: 8,
      actions: noActions({ ...blockingActions('in_progress', false, true) }),
    })
    installAccountBackend({ selectedTeamId: KANBAN_TEAM.id, teams: [KANBAN_TEAM] })
    const taskBackend = installTaskBackend({ details: { 8: task }, activeSprintTaskIds: [8] })
    installBlockingBackend(taskBackend.backend)
    installKanbanBackend({ boards: { [KANBAN_TEAM.id]: { team: KANBAN_TEAM, sprint: SPRINT, items: [task] } } })
    const wrapper = await open('/kanban')
    refuse({
      method: 'PUT',
      path: '/api/tasks/8/status',
      status: 409,
      body: { error: 'Task "Running work" is blocked: its status cannot change until it is unblocked.', code: 'task_blocked' },
    })

    const card = wrapper.get('[data-testid="kanban-card"][data-task-id="8"]')
    await card.get('[data-testid="kanban-card-menu-button"]').trigger('click')
    await settle()
    await wrapper.get('[data-testid="kanban-card"][data-task-id="8"] [data-testid="kanban-menu-status-todo"]').trigger('click')
    await settle()

    expect(wrapper.get('[data-testid="kanban-card"][data-task-id="8"] [data-testid="kanban-card-error"]').text()).toBe(
      'La tâche « Running work » est bloquée : son statut ne peut pas changer avant son déblocage.',
    )
  })
})
