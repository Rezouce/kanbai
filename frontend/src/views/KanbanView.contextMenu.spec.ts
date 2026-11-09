import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend } from '../testing/fakeBlockingBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 107: context menu of the Kanban cards, reachable with the mouse and the keyboard.
 *
 * DOM contract (inside each `kanban-card`, on top of KanbanView.spec.ts and
 * KanbanView.blocking.spec.ts, whose `kanban-card-block` trigger is unchanged):
 * - a « ⋯ » button `kanban-card-menu-button` (native <button type="button">, aria-label,
 *   aria-haspopup="menu", aria-expanded "false" / "true") and a right click on the card
 *   (`contextmenu`, default browser menu prevented) open the menu `kanban-card-menu`
 *   (role="menu"), rendered inside the card (no Teleport); one menu open at a time;
 * - items (role="menuitem"): `kanban-menu-open` (« Ouvrir la tâche », navigates to /tasks/{id})
 *   on every card; `kanban-menu-block` (« Bloquer ») on To do / In progress cards that are not
 *   blocked only. `kanban-menu-block` opens, inside the card, the blocking confirmation
 *   (`confirm-dialog` listing consequencesOf('block', {taskTitle}), mandatory
 *   `task-block-comment`); cancelling sends nothing and leaves the card unblocked;
 * - Escape (keydown on the menu) closes it; opening the menu sends no request.
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

type Json = Record<string, unknown>

function task(id: number, title: string, status: string, blocked = false): Json {
  return taskDetail(id, {
    title,
    team: ALPHA,
    status,
    blocked,
    assignees: status === 'todo' ? [] : [CAROL],
    backlogPosition: id,
    actions: noActions(blockingActions(status, blocked, true)),
  })
}

function setup() {
  const tasks = [task(7, 'Todo work', 'todo'), task(8, 'Running work', 'in_progress'), task(9, 'Finished work', 'done'), task(10, 'Blocked work', 'in_progress', true)]
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const taskBackend = installTaskBackend({
    details: Object.fromEntries(tasks.map((t) => [t.id as number, t])),
    activeSprintTaskIds: tasks.map((t) => t.id as number),
  })
  const blocking = installBlockingBackend(taskBackend.backend)
  const kanban = installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: tasks } } })
  return { blocking, kanban, taskBackend }
}

const mounted: VueWrapper[] = []

async function open() {
  const { wrapper, router } = await mountApp('/kanban')
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

function card(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`) as DOMWrapper<Element>
}

function menuButton(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return (card(wrapper, id).get('[data-testid="kanban-card-menu-button"]')) as DOMWrapper<Element>
}

function menuOf(wrapper: VueWrapper, id: number) {
  return card(wrapper, id).find('[data-testid="kanban-card-menu"]')
}

async function openMenu(wrapper: VueWrapper, id: number): Promise<void> {
  await menuButton(wrapper, id).trigger('click')
  await flushPromises()
}

describe('Kanban: context menu of the cards (TASK 107)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('offers an accessible « ⋯ » button on every card', async () => {
    setup()
    const { wrapper } = await open()

    for (const id of [7, 8, 9, 10]) {
      const button = menuButton(wrapper, id)
      expect(button.element.tagName).toBe('BUTTON')
      expect(button.attributes('type')).toBe('button')
      expect(button.attributes('aria-haspopup')).toBe('menu')
      expect(button.attributes('aria-expanded')).toBe('false')
      expect(button.attributes('aria-label') ?? '').not.toBe('')
      expect(menuOf(wrapper, id).exists()).toBe(false)
    }
  })

  it('opens the menu with the button, without any request', async () => {
    const { blocking, taskBackend } = setup()
    const { wrapper } = await open()
    const before = taskBackend.calls.length

    await openMenu(wrapper, 7)

    expect(menuOf(wrapper, 7).exists()).toBe(true)
    expect(menuOf(wrapper, 7).attributes('role')).toBe('menu')
    expect(menuButton(wrapper, 7).attributes('aria-expanded')).toBe('true')
    expect(menuOf(wrapper, 8).exists()).toBe(false)
    expect(blocking.calls).toEqual([])
    expect(taskBackend.calls.slice(before).filter((call: { method: string }) => call.method !== 'GET')).toEqual([])
  })

  it('opens the menu with a right click and prevents the browser menu', async () => {
    setup()
    const { wrapper } = await open()

    const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, button: 2 })
    card(wrapper, 8).element.dispatchEvent(event)
    await flushPromises()

    expect(event.defaultPrevented).toBe(true)
    expect(menuOf(wrapper, 8).exists()).toBe(true)
  })

  it('keeps one menu open at a time', async () => {
    setup()
    const { wrapper } = await open()

    await openMenu(wrapper, 7)
    await openMenu(wrapper, 8)

    expect(menuOf(wrapper, 7).exists()).toBe(false)
    expect(menuOf(wrapper, 8).exists()).toBe(true)
  })

  it('offers the blocking only for the cards that can be blocked', async () => {
    setup()
    const { wrapper } = await open()

    for (const [id, blockable] of [
      [7, true],
      [8, true],
      [9, false],
      [10, false],
    ] as const) {
      await openMenu(wrapper, id)
      const menu = menuOf(wrapper, id)
      expect(menu.find('[data-testid="kanban-menu-open"]').exists()).toBe(true)
      expect(menu.find('[data-testid="kanban-menu-block"]').exists()).toBe(blockable)
      for (const item of menu.findAll('button')) {
        expect(item.attributes('role')).toBe('menuitem')
      }
    }
  })

  it('asks for the blocking confirmation from the menu; cancelling changes nothing', async () => {
    const { blocking } = setup()
    const { wrapper } = await open()
    await openMenu(wrapper, 8)

    await menuOf(wrapper, 8).get('[data-testid="kanban-menu-block"]').trigger('click')
    await flushPromises()

    const dialog = card(wrapper, 8).get('[data-testid="confirm-dialog"]')
    expect(dialog.findAll('[data-testid="confirm-dialog-consequence"]').map((item) => item.text())).toEqual(consequencesOf('block', { taskTitle: 'Running work' }))
    expect(dialog.find('[data-testid="task-block-comment"]').exists()).toBe(true)
    expect(blocking.calls).toEqual([])

    await dialog.get('[data-testid="task-block-comment"]').setValue('Waiting')
    await card(wrapper, 8).get('[data-testid="confirm-dialog-cancel"]').trigger('click')
    await flushPromises()

    expect(blocking.calls).toEqual([])
    expect(card(wrapper, 8).find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(card(wrapper, 8).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
  })

  it('closes with Escape', async () => {
    setup()
    const { wrapper } = await open()
    await openMenu(wrapper, 7)

    await menuOf(wrapper, 7).trigger('keydown', { key: 'Escape' })
    await flushPromises()

    expect(menuOf(wrapper, 7).exists()).toBe(false)
    expect(menuButton(wrapper, 7).attributes('aria-expanded')).toBe('false')
  })

  it('opens the task from the menu', async () => {
    setup()
    const { wrapper, router } = await open()
    await openMenu(wrapper, 9)

    await menuOf(wrapper, 9).get('[data-testid="kanban-menu-open"]').trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/tasks/9')
  })
})
