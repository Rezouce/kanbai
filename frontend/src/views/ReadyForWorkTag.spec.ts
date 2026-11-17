import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import type { Router } from 'vue-router'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend, type FakeBacklogBackend } from '../testing/fakeBacklogBackend'
import { installKanbanBackend, kanbanItem, type FakeKanbanBackend } from '../testing/fakeKanbanBackend'

/**
 * TASK 094: the "Ready for work" and "Blocked" tags on the lists (backlog /backlog and Kanban
 * /kanban), read from the `readyForWork` and `blocked` fields of the task JSON (computed by the
 * backend, src/Service/Task/ReadyForWork.php). The whole SPA is mounted (mountApp) on top of
 * fakeAccountBackend, fakeBacklogBackend and fakeKanbanBackend.
 *
 * DOM contract:
 * - backlog row (`backlog-task`, data-task-id): `backlog-task-ready` ("Ready for work") only when
 *   the task is Ready for work and not blocked; `backlog-task-blocked` ("Blocked") only when the
 *   task is blocked;
 * - Kanban card (`kanban-card`, data-task-id): `kanban-card-ready` ("Ready for work") only when
 *   the task is Ready for work and not blocked; `kanban-card-blocked` ("Blocked") only when
 *   blocked;
 * - a blocked task never shows the Ready for work tag, even if the API says readyForWork: the
 *   view guards it;
 * - the tags are computed indicators: they are not form controls, buttons nor links, and clicking
 *   them sends no request;
 * - the tags follow the API: once an action removed the condition (task blocked, approval
 *   withdrawn...), the next load of the list no longer shows the tag.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

type Json = Record<string, unknown>

/** Backlog: 101 Ready, 102 not Ready, 103 blocked (the API still says readyForWork), 104 blocked not Ready. */
function backlogItems(): Json[] {
  return [
    backlogTask(101, ALPHA, { title: 'Ready task', backlogPosition: 0, readyForWork: true, approvalCount: 2 }),
    backlogTask(102, ALPHA, { title: 'Not ready task', backlogPosition: 1, readyForWork: false }),
    backlogTask(103, ALPHA, { title: 'Blocked ready task', backlogPosition: 2, readyForWork: true, blocked: true }),
    backlogTask(104, ALPHA, { title: 'Blocked task', backlogPosition: 3, readyForWork: false, blocked: true }),
  ]
}

/** Kanban of the active sprint, same four situations. */
function kanbanItems(): Json[] {
  const team = { id: ALPHA.id, name: ALPHA.name }
  return [
    kanbanItem(201, { title: 'Ready card', team, status: 'todo', backlogPosition: 0, readyForWork: true }),
    kanbanItem(202, { title: 'Not ready card', team, status: 'todo', backlogPosition: 1, readyForWork: false }),
    kanbanItem(203, {
      title: 'Blocked ready card',
      team,
      status: 'in_progress',
      backlogPosition: 2,
      readyForWork: true,
      blocked: true,
    }),
    kanbanItem(204, { title: 'Blocked card', team, status: 'in_progress', backlogPosition: 3, blocked: true }),
  ]
}

function setup(): { backlog: FakeBacklogBackend; kanban: FakeKanbanBackend; requests: () => Array<[string, string]> } {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const backlog = installBacklogBackend({ teams: [ALPHA], backlogs: { [ALPHA.id]: backlogItems() } })
  const kanban = installKanbanBackend({
    boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: kanbanItems() } },
  })
  const fetchMock = globalThis.fetch as unknown as ReturnType<typeof vi.fn>
  const requests = (): Array<[string, string]> =>
    fetchMock.mock.calls.map(([input, init]) => [
      String((init as RequestInit | undefined)?.method ?? 'GET').toUpperCase(),
      typeof input === 'string' ? input : String(input),
    ])
  return { backlog: backlog.backend, kanban: kanban.backend, requests }
}

const mounted: VueWrapper[] = []

async function open(path: string): Promise<{ wrapper: VueWrapper; router: Router }> {
  const app = await mountApp(path)
  mounted.push(app.wrapper)
  await settle()
  return app
}

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

/** Leaves the screen and comes back to it: the list is loaded again from the API. */
async function reopen(router: Router, path: string, elsewhere: string): Promise<void> {
  await router.push(elsewhere)
  await settle()
  await router.push(path)
  await settle()
}

function backlogRow(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return (wrapper.get(`[data-testid="view-backlog"] [data-testid="backlog-task"][data-task-id="${id}"]`)) as DOMWrapper<Element>
}

function kanbanCard(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return (wrapper.get(`[data-testid="view-kanban"] [data-testid="kanban-card"][data-task-id="${id}"]`)) as DOMWrapper<Element>
}

function expectIndicator(tag: Omit<DOMWrapper<Element>, 'exists'>, text: string): void {
  expect(tag.text().trim()).toBe(text)
  const element = tag.element
  expect(['BUTTON', 'A', 'INPUT', 'SELECT', 'TEXTAREA']).not.toContain(element.tagName)
  expect(element.querySelector('button, a, input, select, textarea')).toBeNull()
  expect(element.closest('button')).toBeNull()
  expect(element.getAttribute('contenteditable')).not.toBe('true')
  expect(element.getAttribute('role')).not.toBe('button')
}

function updateBacklogTask(backend: FakeBacklogBackend, id: number, changes: Json): void {
  const task = backend.backlogs[ALPHA.id].find((t) => t.id === id)!
  Object.assign(task, changes)
}

function updateKanbanItem(backend: FakeKanbanBackend, id: number, changes: Json): void {
  const item = backend.boards[ALPHA.id].items.find((t) => t.id === id)!
  Object.assign(item, changes)
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TASK 094: Ready for work tag on the backlog', () => {
  it('shows the Ready for work tag on the rows of the tasks that are Ready for work', async () => {
    setup()
    const { wrapper } = await open('/backlog')

    const ready = backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]')
    expect(ready.exists()).toBe(true)
    expect(ready.text().trim()).toBe('Prête pour le travail')
  })

  it('shows no Ready for work tag on a task that is not Ready for work', async () => {
    setup()
    const { wrapper } = await open('/backlog')

    expect(backlogRow(wrapper, 102).find('[data-testid="backlog-task-ready"]').exists()).toBe(false)
    expect(backlogRow(wrapper, 102).text()).not.toContain('Prête pour le travail')
  })

  it('shows the Blocked tag on a blocked task only', async () => {
    setup()
    const { wrapper } = await open('/backlog')

    for (const id of [103, 104]) {
      const blocked = backlogRow(wrapper, id).find('[data-testid="backlog-task-blocked"]')
      expect(blocked.exists(), `Blocked tag of task ${id}`).toBe(true)
      expect(blocked.text().trim()).toBe('Bloquée')
    }
    for (const id of [101, 102]) {
      expect(backlogRow(wrapper, id).find('[data-testid="backlog-task-blocked"]').exists()).toBe(false)
    }
  })

  it('never shows Ready for work on a blocked task, even when the API says readyForWork', async () => {
    setup()
    const { wrapper } = await open('/backlog')

    for (const id of [103, 104]) {
      expect(backlogRow(wrapper, id).find('[data-testid="backlog-task-ready"]').exists()).toBe(false)
      expect(backlogRow(wrapper, id).text()).not.toContain('Prête pour le travail')
    }
  })

  it('shows the tags as indicators that cannot be changed from the interface', async () => {
    const { requests } = setup()
    const { wrapper } = await open('/backlog')

    const ready = backlogRow(wrapper, 101).get('[data-testid="backlog-task-ready"]')
    const blocked = backlogRow(wrapper, 104).get('[data-testid="backlog-task-blocked"]')
    expectIndicator(ready, 'Prête pour le travail')
    expectIndicator(blocked, 'Bloquée')

    const before = requests().length
    await ready.trigger('click')
    await blocked.trigger('click')
    await settle()

    expect(requests().slice(before).filter(([method]) => method !== 'GET')).toEqual([])
    expect(backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]').exists()).toBe(true)
    expect(backlogRow(wrapper, 104).find('[data-testid="backlog-task-blocked"]').exists()).toBe(true)
  })

  it('removes the Ready for work tag once an approval withdrawal made the task not ready', async () => {
    const { backlog } = setup()
    const { wrapper, router } = await open('/backlog')
    expect(backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]').exists()).toBe(true)

    updateBacklogTask(backlog, 101, { readyForWork: false, approvalCount: 1 })
    await reopen(router, '/backlog', '/kanban')

    expect(backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]').exists()).toBe(false)
    expect(backlogRow(wrapper, 101).text()).not.toContain('Prête pour le travail')
  })

  it('replaces Ready for work by Blocked once the task got blocked', async () => {
    const { backlog } = setup()
    const { wrapper, router } = await open('/backlog')

    updateBacklogTask(backlog, 101, { blocked: true, readyForWork: false })
    await reopen(router, '/backlog', '/kanban')

    expect(backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]').exists()).toBe(false)
    expect(backlogRow(wrapper, 101).get('[data-testid="backlog-task-blocked"]').text().trim()).toBe('Bloquée')
  })

  it('removes the tag when the list is reloaded by a filter of the backlog', async () => {
    const { backlog } = setup()
    const { wrapper } = await open('/backlog')
    expect(backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]').exists()).toBe(true)

    updateBacklogTask(backlog, 101, { readyForWork: false })
    await wrapper.get('[data-testid="backlog-include-done"]').setValue(true)
    await settle()

    expect(backlogRow(wrapper, 101).find('[data-testid="backlog-task-ready"]').exists()).toBe(false)
  })
})

describe('TASK 094: Ready for work tag on the Kanban', () => {
  it('shows the Ready for work tag on the cards of the tasks that are Ready for work', async () => {
    setup()
    const { wrapper } = await open('/kanban')

    const ready = kanbanCard(wrapper, 201).find('[data-testid="kanban-card-ready"]')
    expect(ready.exists()).toBe(true)
    expect(ready.text().trim()).toBe('Prête pour le travail')
    expect(kanbanCard(wrapper, 202).find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
  })

  it('shows the Blocked tag on a blocked task only', async () => {
    setup()
    const { wrapper } = await open('/kanban')

    for (const id of [203, 204]) {
      expect(kanbanCard(wrapper, id).get('[data-testid="kanban-card-blocked"]').text().trim()).toBe('Bloquée')
    }
    for (const id of [201, 202]) {
      expect(kanbanCard(wrapper, id).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
    }
  })

  it('never shows Ready for work on a blocked task, even when the API says readyForWork', async () => {
    setup()
    const { wrapper } = await open('/kanban')

    for (const id of [203, 204]) {
      expect(kanbanCard(wrapper, id).find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
      expect(kanbanCard(wrapper, id).text()).not.toContain('Prête pour le travail')
    }
  })

  it('shows the tags as indicators that cannot be changed from the interface', async () => {
    const { requests } = setup()
    const { wrapper } = await open('/kanban')

    const ready = kanbanCard(wrapper, 201).get('[data-testid="kanban-card-ready"]')
    const blocked = kanbanCard(wrapper, 204).get('[data-testid="kanban-card-blocked"]')
    expectIndicator(ready, 'Prête pour le travail')
    expectIndicator(blocked, 'Bloquée')

    const before = requests().length
    await ready.trigger('click')
    await blocked.trigger('click')
    await settle()

    expect(requests().slice(before).filter(([method]) => method !== 'GET')).toEqual([])
    expect(kanbanCard(wrapper, 201).find('[data-testid="kanban-card-ready"]').exists()).toBe(true)
  })

  it('removes the Ready for work tag once the condition is gone', async () => {
    const { kanban } = setup()
    const { wrapper, router } = await open('/kanban')
    expect(kanbanCard(wrapper, 201).find('[data-testid="kanban-card-ready"]').exists()).toBe(true)

    updateKanbanItem(kanban, 201, { readyForWork: false })
    await reopen(router, '/kanban', '/backlog')

    expect(kanbanCard(wrapper, 201).find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
    expect(kanbanCard(wrapper, 201).text()).not.toContain('Prête pour le travail')
  })

  it('replaces Ready for work by Blocked once the task got blocked', async () => {
    const { kanban } = setup()
    const { wrapper, router } = await open('/kanban')

    // Even if the API still reported readyForWork, a blocked task must not show it.
    updateKanbanItem(kanban, 201, { blocked: true })
    await reopen(router, '/kanban', '/backlog')

    expect(kanbanCard(wrapper, 201).find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
    expect(kanbanCard(wrapper, 201).get('[data-testid="kanban-card-blocked"]').text().trim()).toBe('Bloquée')
  })
})
