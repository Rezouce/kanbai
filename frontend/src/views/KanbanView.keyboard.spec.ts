import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend } from '../testing/fakeBlockingBackend'

/**
 * TASK 187: keyboard accessibility of the Kanban card menu (on top of KanbanView.contextMenu.spec.ts).
 *
 * - Whichever way the menu opens (« ⋯ » button or right click on the card), the focus goes to its
 *   first item (`kanban-menu-open`).
 * - Escape pressed anywhere in the document (keydown on document, as in the backlog) closes the open
 *   menu, including a menu opened with the mouse while the focus is elsewhere.
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

function setup(): void {
  const tasks = [7, 8].map((id) =>
    taskDetail(id, {
      title: `Work ${id}`,
      team: ALPHA,
      status: id === 7 ? 'todo' : 'in_progress',
      blocked: false,
      assignees: id === 7 ? [] : [CAROL],
      backlogPosition: id,
      actions: noActions(blockingActions(id === 7 ? 'todo' : 'in_progress', false, true)),
    }),
  )
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const taskBackend = installTaskBackend({
    details: Object.fromEntries(tasks.map((t) => [t.id as number, t])),
    activeSprintTaskIds: tasks.map((t) => t.id as number),
  })
  installBlockingBackend(taskBackend.backend)
  installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: tasks } } })
}

const mounted: VueWrapper[] = []

async function open(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/kanban', { attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

function card(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`) as DOMWrapper<Element>
}

function menuOf(wrapper: VueWrapper, id: number) {
  return card(wrapper, id).find('[data-testid="kanban-card-menu"]')
}

async function rightClick(wrapper: VueWrapper, id: number): Promise<void> {
  card(wrapper, id).element.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true, button: 2 }))
  await flushPromises()
}

async function pressEscapeOnDocument(): Promise<void> {
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
  await flushPromises()
}

describe('Kanban: keyboard accessibility of the card menu (TASK 187)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('focuses the first item of a menu opened with a right click', async () => {
    setup()
    const wrapper = await open()

    await rightClick(wrapper, 8)

    expect(menuOf(wrapper, 8).exists()).toBe(true)
    expect(document.activeElement).toBe(menuOf(wrapper, 8).get('[data-testid="kanban-menu-open"]').element)
  })

  it('focuses the first item of a menu opened with the « ⋯ » button', async () => {
    setup()
    const wrapper = await open()

    await card(wrapper, 7).get('[data-testid="kanban-card-menu-button"]').trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(menuOf(wrapper, 7).get('[data-testid="kanban-menu-open"]').element)
  })

  it('closes a menu opened with a right click with Escape pressed on the document', async () => {
    setup()
    const wrapper = await open()
    await rightClick(wrapper, 8)
    ;(document.activeElement as HTMLElement | null)?.blur()

    await pressEscapeOnDocument()

    expect(menuOf(wrapper, 8).exists()).toBe(false)
    expect(card(wrapper, 8).get('[data-testid="kanban-card-menu-button"]').attributes('aria-expanded')).toBe('false')
  })

  it('stops listening to the document once the view is left', async () => {
    setup()
    const wrapper = await open()
    const removed = vi.spyOn(document, 'removeEventListener')

    wrapper.unmount()
    mounted.splice(mounted.indexOf(wrapper), 1)

    expect(removed.mock.calls.some(([type]) => type === 'keydown')).toBe(true)
    removed.mockRestore()
  })
})
