import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'

/**
 * TASK 107: the context menu of the backlog rows is reachable with the mouse AND the keyboard.
 *
 * DOM contract on top of BacklogView.reorder.spec.ts (right click on a row opens
 * `backlog-task-menu` with `backlog-move-top` / `backlog-move-bottom`):
 * - each row has a « ⋯ » button `backlog-task-menu-button` (a native <button type="button">, so
 *   focusable and activated with Enter / Space) with an accessible name (aria-label),
 *   aria-haspopup="menu" and aria-expanded ("false" closed, "true" while its menu is open);
 *   activating it opens the same `backlog-task-menu` (role="menu", rendered inside the view, no
 *   Teleport) for that row;
 * - the menu actions are role="menuitem" buttons: `backlog-menu-open` (« Ouvrir la tâche »,
 *   navigates to /tasks/{id}), `backlog-move-top`, `backlog-move-bottom` (TASK 093, unchanged
 *   requests);
 * - Escape (keydown on the menu) closes the menu without any request;
 * - opening the menu sends no request.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  return installBacklogBackend({
    teams: [ALPHA],
    backlogs: {
      [ALPHA.id]: [
        backlogTask(101, ALPHA, { title: 'A', backlogPosition: 0 }),
        backlogTask(102, ALPHA, { title: 'B', backlogPosition: 10 }),
        backlogTask(103, ALPHA, { title: 'C', backlogPosition: 20 }),
      ],
    },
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

async function openBacklog() {
  const { wrapper, router } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  return { wrapper, router }
}

function row(wrapper: VueWrapper, taskId: number): DOMWrapper<Element> {
  return (wrapper.get(`[data-testid="view-backlog"] [data-testid="backlog-task"][data-task-id="${taskId}"]`)) as DOMWrapper<Element>
}

function menuButton(wrapper: VueWrapper, taskId: number): DOMWrapper<Element> {
  return (row(wrapper, taskId).get('[data-testid="backlog-task-menu-button"]')) as DOMWrapper<Element>
}

function menu(wrapper: VueWrapper) {
  return wrapper.find('[data-testid="view-backlog"] [data-testid="backlog-task-menu"]')
}

function rowIds(wrapper: VueWrapper): number[] {
  return wrapper.findAll('[data-testid="view-backlog"] [data-testid="backlog-task"]').map((r) => Number(r.attributes('data-task-id')))
}

async function openWithButton(wrapper: VueWrapper, taskId: number): Promise<void> {
  await menuButton(wrapper, taskId).trigger('click')
  await settle()
}

describe('BacklogView: context menu accessible with the keyboard (TASK 107)', () => {
  it('offers an accessible « ⋯ » button on each row', async () => {
    setup()
    const { wrapper } = await openBacklog()

    for (const id of [101, 102, 103]) {
      const button = menuButton(wrapper, id)
      expect(button.element.tagName).toBe('BUTTON')
      expect(button.attributes('type')).toBe('button')
      expect(button.attributes('aria-haspopup')).toBe('menu')
      expect(button.attributes('aria-expanded')).toBe('false')
      expect(button.attributes('aria-label') ?? '').not.toBe('')
    }
    expect(menu(wrapper).exists()).toBe(false)
  })

  it('opens the menu with the button, without any request', async () => {
    const { calls } = setup()
    const { wrapper } = await openBacklog()
    const before = calls.length

    await openWithButton(wrapper, 102)

    expect(menu(wrapper).exists()).toBe(true)
    expect(menu(wrapper).attributes('role')).toBe('menu')
    expect(menuButton(wrapper, 102).attributes('aria-expanded')).toBe('true')
    const items = menu(wrapper).findAll('[role="menuitem"]').map((item) => item.attributes('data-testid'))
    expect(items).toEqual(expect.arrayContaining(['backlog-menu-open', 'backlog-move-top', 'backlog-move-bottom']))
    expect(calls.slice(before).filter((call) => call.method !== 'GET')).toEqual([])
  })

  it('moves the task chosen with the button (reordering from the menu)', async () => {
    const { calls } = setup()
    const { wrapper } = await openBacklog()

    await openWithButton(wrapper, 103)
    await menu(wrapper).get('[data-testid="backlog-move-top"]').trigger('click')
    await settle()

    const puts = calls.filter((call) => call.method === 'PUT')
    expect(puts).toHaveLength(1)
    expect(puts[0].url).toBe('/api/tasks/103/backlog-position')
    expect(puts[0].body).toEqual({ position: 'top' })
    expect(rowIds(wrapper)).toEqual([103, 101, 102])
    expect(menu(wrapper).exists()).toBe(false)
  })

  it('closes with Escape without any request', async () => {
    const { calls } = setup()
    const { wrapper } = await openBacklog()
    await openWithButton(wrapper, 101)

    await menu(wrapper).trigger('keydown', { key: 'Escape' })
    await settle()

    expect(menu(wrapper).exists()).toBe(false)
    expect(menuButton(wrapper, 101).attributes('aria-expanded')).toBe('false')
    expect(calls.filter((call) => call.method === 'PUT')).toEqual([])
    expect(rowIds(wrapper)).toEqual([101, 102, 103])
  })

  it('opens the task from the menu', async () => {
    setup()
    const { wrapper, router } = await openBacklog()
    await openWithButton(wrapper, 102)

    await menu(wrapper).get('[data-testid="backlog-menu-open"]').trigger('click')
    await settle()

    expect(router.currentRoute.value.path).toBe('/tasks/102')
  })

  it('still opens with a right click (mouse)', async () => {
    setup()
    const { wrapper } = await openBacklog()

    const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, button: 2 })
    row(wrapper, 102).element.dispatchEvent(event)
    await settle()

    expect(event.defaultPrevented).toBe(true)
    expect(menu(wrapper).exists()).toBe(true)
    expect(menu(wrapper).find('[data-testid="backlog-menu-open"]').exists()).toBe(true)
  })

  it('stays inside the window when the « ⋯ » button is at its right or bottom edge', async () => {
    setup()
    const { wrapper } = await openBacklog()
    vi.stubGlobal('innerWidth', 1000)
    vi.stubGlobal('innerHeight', 600)
    const rect = (left: number, top: number, width: number, height: number) =>
      ({ left, top, width, height, right: left + width, bottom: top + height, x: left, y: top, toJSON: () => ({}) }) as DOMRect
    vi.spyOn(menuButton(wrapper, 102).element, 'getBoundingClientRect').mockReturnValue(rect(980, 580, 16, 16))
    const menuRect = vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(rect(0, 0, 220, 100))

    await openWithButton(wrapper, 102)

    const style = (menu(wrapper).element as HTMLElement).style
    // Shifted left so that its 220 px fit (1000 - 220 - 8), and above the button (580 - 100).
    expect(style.left).toBe('772px')
    expect(style.top).toBe('480px')
    menuRect.mockRestore()
  })
})
