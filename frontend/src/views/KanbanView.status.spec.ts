import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import type { Router } from 'vue-router'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, ME, installTaskBackend, noActions, statusTargetsOf, taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 097, functional journey: from the Kanban (/kanban) a card opens the task detail
 * (/tasks/:id), where the transitions allowed by the API (actions.statusTargets) are offered; after
 * a change the Kanban shows the task in the column of its new status, with the developer
 * automatically assigned when a To do task without assignee went In progress.
 *
 * The task backend and the Kanban backend share the same task objects: PUT /api/tasks/{id}/status
 * changes them in place, so the next GET /api/teams/{id}/kanban reflects the change, like the real
 * API.
 *
 * DOM contract on top of KanbanView.spec.ts: each kanban-card contains a link (<a>) to the task
 * detail page, href "/tasks/<id>" (router link, so the detail opens in the SPA).
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

function task(id: number, title: string, status: string, options: { assignees?: unknown[]; blocked?: boolean; backlogPosition?: number } = {}) {
  const { assignees = [], blocked = false, backlogPosition = id } = options
  return taskDetail(id, {
    title,
    team: ALPHA,
    status,
    blocked,
    assignees,
    backlogPosition,
    actions: noActions({ assign: !blocked, statusTargets: statusTargetsOf(status, blocked, true) }),
  })
}

function setup(tasks: Array<Record<string, unknown>>) {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const taskBackend = installTaskBackend({
    details: Object.fromEntries(tasks.map((t) => [t.id as number, t])),
    activeSprintTaskIds: tasks.map((t) => t.id as number),
  })
  // Same objects as the details: a status change is visible on the board.
  installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: tasks } } })
  return taskBackend
}

const mounted: VueWrapper[] = []

function column(wrapper: VueWrapper, status: string) {
  const found = wrapper
    .findAll('[data-testid="view-kanban"] [data-testid="kanban-column"]')
    .find((c) => c.attributes('data-status') === status)
  expect(found, `column ${status}`).toBeDefined()
  return found!
}

function cardIdsOf(wrapper: VueWrapper, status: string): number[] {
  return column(wrapper, status)
    .findAll('[data-testid="kanban-card"]')
    .map((card) => Number(card.attributes('data-task-id')))
}

function card(wrapper: VueWrapper, id: number) {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`)
}

async function openFromCard(wrapper: VueWrapper, router: Router, id: number): Promise<void> {
  const link = card(wrapper, id)
    .findAll('a')
    .find((a) => a.attributes('href') === `/tasks/${id}`)
  expect(link, `link of card ${id} to its detail`).toBeDefined()
  await link!.trigger('click')
  await flushPromises()
  expect(router.currentRoute.value.path).toBe(`/tasks/${id}`)
}

async function backToKanban(wrapper: VueWrapper, router: Router): Promise<void> {
  router.back()
  await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/kanban'))
  await flushPromises()
  expect(wrapper.find('[data-testid="view-kanban"]').exists()).toBe(true)
}

function statusButtons(wrapper: VueWrapper): string[] {
  return wrapper
    .findAll('[data-testid^="action-status-"]')
    .map((button) => button.attributes('data-testid')!.replace('action-status-', ''))
    .sort()
}

async function move(wrapper: VueWrapper, target: string): Promise<void> {
  await wrapper.get(`[data-testid="action-status-${target}"]`).trigger('click')
  await flushPromises()
}

async function open(path: string): Promise<{ wrapper: VueWrapper; router: Router }> {
  const app = await mountApp(path)
  mounted.push(app.wrapper)
  await flushPromises()
  return app
}

describe('status transitions from the Kanban (TASK 097)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('opens the detail of a card through a link to /tasks/:id', async () => {
    setup([task(7, 'Write the docs', 'todo')])
    const { wrapper, router } = await open('/kanban')

    await openFromCard(wrapper, router, 7)

    expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Write the docs')
  })

  it('takes a To do task without assignee: it goes In progress, assigned to the current developer', async () => {
    const { calls } = setup([task(7, 'Write the docs', 'todo'), task(8, 'Other work', 'todo', { assignees: [CAROL] })])
    const { wrapper, router } = await open('/kanban')
    expect(cardIdsOf(wrapper, 'todo')).toEqual([7, 8])

    await openFromCard(wrapper, router, 7)
    expect(statusButtons(wrapper)).toEqual(['in_progress'])
    await move(wrapper, 'in_progress')
    expect(calls.filter((c) => c.method === 'PUT').map((c) => c.body)).toEqual([{ status: 'in_progress' }])
    expect(wrapper.get(`[data-testid="task-detail-assignee-${ME.id}"]`).text()).toContain('Bob')

    await backToKanban(wrapper, router)
    expect(cardIdsOf(wrapper, 'todo')).toEqual([8])
    expect(cardIdsOf(wrapper, 'in_progress')).toEqual([7])
    expect(card(wrapper, 7).findAll('[data-testid="kanban-card-assignee"] [data-testid="developer-badge-name"]').map((a) => a.text().trim())).toEqual(['Bob'])
  })

  it('finishes an In progress task, then reopens it while the sprint is active', async () => {
    setup([task(7, 'Write the docs', 'in_progress', { assignees: [CAROL] })])
    const { wrapper, router } = await open('/kanban')

    await openFromCard(wrapper, router, 7)
    expect(statusButtons(wrapper)).toEqual(['done', 'todo'])
    await move(wrapper, 'done')
    await backToKanban(wrapper, router)
    expect(cardIdsOf(wrapper, 'done')).toEqual([7])

    await openFromCard(wrapper, router, 7)
    expect(statusButtons(wrapper)).toEqual(['in_progress', 'todo'])
    await move(wrapper, 'todo')
    await backToKanban(wrapper, router)
    expect(cardIdsOf(wrapper, 'done')).toEqual([])
    expect(cardIdsOf(wrapper, 'todo')).toEqual([7])
    // Already assigned: nobody is added.
    expect(card(wrapper, 7).findAll('[data-testid="kanban-card-assignee"] [data-testid="developer-badge-name"]').map((a) => a.text().trim())).toEqual(['Carol'])
  })

  it('offers no transition for a blocked card, and the card stays in its column', async () => {
    const { calls } = setup([task(7, 'Blocked work', 'in_progress', { assignees: [CAROL], blocked: true })])
    const { wrapper, router } = await open('/kanban')

    await openFromCard(wrapper, router, 7)
    expect(statusButtons(wrapper)).toEqual([])

    await backToKanban(wrapper, router)
    expect(cardIdsOf(wrapper, 'in_progress')).toEqual([7])
    expect(calls.filter((c) => c.method === 'PUT')).toEqual([])
  })
})
