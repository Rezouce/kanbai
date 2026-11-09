import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'

/**
 * TASK 093: reordering the backlog screen (/backlog) by drag-and-drop and by a right-click menu.
 * Fake API: src/testing/fakeBacklogBackend.ts (GET /api/teams/{id}/backlog and
 * PUT /api/tasks/{id}/backlog-position, see its contract) on top of fakeAccountBackend.
 *
 * DOM contract (inside data-testid="view-backlog", in addition to the TASK 092 one):
 * - drag-and-drop (HTML5 events dragstart / dragenter / dragover / drop / dragend on the
 *   `backlog-task` rows; the view must not depend on `dataTransfer` being a real DataTransfer):
 *   - a row is `draggable="true"` unless its task is in an active sprint (`inActiveSprint`);
 *     such a row is not draggable and dragging it sends nothing;
 *   - dropping task T on the row of task R sends ONE PUT /api/tasks/{T}/backlog-position:
 *     {"beforeTaskId": R} when T was shown below R (dragged upward), {"afterTaskId": R} when T was
 *     shown above R (dragged downward), so T takes the place of R in the shown order. Any row may
 *     be the drop target, a task in an active sprint included. Dropping a row on itself sends
 *     nothing;
 * - right click (`contextmenu`, default browser menu prevented) on a row opens a menu
 *   `backlog-task-menu` rendered inside the view (no Teleport) with the actions `backlog-move-top`
 *   ("Mettre en haut du backlog" -> {"position": "top"}) and `backlog-move-bottom`
 *   ("Mettre à la fin du backlog" -> {"position": "bottom"}); choosing an action closes the menu.
 *   For a task in an active sprint, the menu either does not open or its actions are disabled:
 *   no request is sent;
 * - only the moved task is sent: never a list of positions, so the tasks hidden by the filters
 *   (Done, active sprint) are never repositioned by the view;
 * - after a successful move the rows show the new backlog order (as the API returns it);
 * - a refused move (non-2xx) shows the API message in `backlog-move-error` (role="alert") and the
 *   rows keep the backlog order of the API (unchanged).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

/** Visible by default: 101, 102, 103, 104. Hidden: 110 (Done), 111 (active sprint). */
function alphaBacklog() {
  return [
    backlogTask(101, ALPHA, { title: 'A', backlogPosition: 0 }),
    backlogTask(110, ALPHA, { title: 'Done task', backlogPosition: 10, status: 'done' }),
    backlogTask(102, ALPHA, { title: 'B', backlogPosition: 20 }),
    backlogTask(111, ALPHA, { title: 'Sprint task', backlogPosition: 30, inActiveSprint: true }),
    backlogTask(103, ALPHA, { title: 'C', backlogPosition: 40 }),
    backlogTask(104, ALPHA, { title: 'D', backlogPosition: 50 }),
  ]
}

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  return installBacklogBackend({ teams: [ALPHA], backlogs: { [ALPHA.id]: alphaBacklog() } })
}

const mounted: VueWrapper[] = []

async function openBacklog(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await settle()
  return wrapper
}

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

function rows(wrapper: VueWrapper) {
  return wrapper.findAll('[data-testid="view-backlog"] [data-testid="backlog-task"]')
}

function rowIds(wrapper: VueWrapper): number[] {
  return rows(wrapper).map((r) => Number(r.attributes('data-task-id')))
}

function row(wrapper: VueWrapper, taskId: number): DOMWrapper<Element> {
  const found = rows(wrapper).find((r) => Number(r.attributes('data-task-id')) === taskId)
  expect(found, `row of task ${taskId}`).toBeDefined()
  return found!
}

function puts(calls: { method: string; url: string; body: unknown }[]) {
  return calls.filter((call) => call.method === 'PUT')
}

function position(backend: ReturnType<typeof setup>['backend'], taskId: number): number {
  return Number(backend.backlogs[ALPHA.id].find((task) => task.id === taskId)!.backlogPosition)
}

/** Minimal DataTransfer: jsdom has none. */
function dataTransfer() {
  const data: Record<string, string> = {}
  return {
    dropEffect: 'none',
    effectAllowed: 'all',
    types: [] as string[],
    files: [],
    items: [],
    setData(type: string, value: string) {
      data[type] = value
      this.types.push(type)
    },
    getData: (type: string) => data[type] ?? '',
    clearData: () => undefined,
    setDragImage: () => undefined,
  }
}

async function drag(wrapper: VueWrapper, fromId: number, toId: number): Promise<void> {
  const source = row(wrapper, fromId)
  const target = row(wrapper, toId)
  const transfer = dataTransfer()
  await source.trigger('dragstart', { dataTransfer: transfer })
  await target.trigger('dragenter', { dataTransfer: transfer })
  await target.trigger('dragover', { dataTransfer: transfer })
  await target.trigger('drop', { dataTransfer: transfer })
  await source.trigger('dragend', { dataTransfer: transfer })
  await settle()
}

async function check(wrapper: VueWrapper, testId: string, checked: boolean): Promise<void> {
  await wrapper.get(`[data-testid="view-backlog"] [data-testid="${testId}"]`).setValue(checked)
  await settle()
}

/** Dispatches a cancelable right click on the row; returns whether the default was prevented. */
async function rightClick(wrapper: VueWrapper, taskId: number): Promise<boolean> {
  const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true, button: 2 })
  row(wrapper, taskId).element.dispatchEvent(event)
  await settle()
  return event.defaultPrevented
}

function menu(wrapper: VueWrapper) {
  return wrapper.find('[data-testid="view-backlog"] [data-testid="backlog-task-menu"]')
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TASK 093: drag-and-drop in the backlog', () => {
  it('makes the rows draggable', async () => {
    setup()
    const wrapper = await openBacklog()

    expect(rowIds(wrapper)).toEqual([101, 102, 103, 104])
    for (const id of [101, 102, 103, 104]) {
      expect(row(wrapper, id).attributes('draggable')).toBe('true')
    }
  })

  it('moves a task dragged upward before the task it is dropped on', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()

    await drag(wrapper, 104, 102)

    expect(puts(backlog.calls)).toHaveLength(1)
    const [put] = puts(backlog.calls)
    expect(new URL(put.url, 'http://localhost').pathname).toBe('/api/tasks/104/backlog-position')
    expect(put.body).toEqual({ beforeTaskId: 102 })
    expect(rowIds(wrapper)).toEqual([101, 104, 102, 103])
  })

  it('moves a task dragged downward after the task it is dropped on', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()

    await drag(wrapper, 101, 103)

    expect(puts(backlog.calls).map((call) => call.body)).toEqual([{ afterTaskId: 103 }])
    expect(new URL(puts(backlog.calls)[0].url, 'http://localhost').pathname).toBe('/api/tasks/101/backlog-position')
    expect(rowIds(wrapper)).toEqual([102, 103, 101, 104])
  })

  it('persists the new order: it is still there after a reload', async () => {
    setup()
    const first = await openBacklog()
    await drag(first, 104, 101)
    expect(rowIds(first)).toEqual([104, 101, 102, 103])

    first.unmount()
    mounted.splice(mounted.indexOf(first), 1)
    const second = await openBacklog()

    expect(rowIds(second)).toEqual([104, 101, 102, 103])
  })

  it('sends nothing when a row is dropped on itself', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()

    await drag(wrapper, 102, 102)

    expect(puts(backlog.calls)).toHaveLength(0)
    expect(rowIds(wrapper)).toEqual([101, 102, 103, 104])
  })

  it('does not let a task in an active sprint be dragged', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()
    await check(wrapper, 'backlog-include-active-sprint', true)
    expect(rowIds(wrapper)).toEqual([101, 102, 111, 103, 104])

    expect(row(wrapper, 111).attributes('draggable')).not.toBe('true')
    expect(row(wrapper, 103).attributes('draggable')).toBe('true')

    await drag(wrapper, 111, 101)

    expect(puts(backlog.calls)).toHaveLength(0)
    expect(rowIds(wrapper)).toEqual([101, 102, 111, 103, 104])
    expect(position(backlog.backend, 111)).toBe(30)
  })

  it('accepts a task in an active sprint as drop target', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()
    await check(wrapper, 'backlog-include-active-sprint', true)

    await drag(wrapper, 104, 111)

    expect(puts(backlog.calls).map((call) => call.body)).toEqual([{ beforeTaskId: 111 }])
    expect(rowIds(wrapper)).toEqual([101, 102, 104, 111, 103])
    expect(position(backlog.backend, 111)).toBe(30)
  })

  it('shows the API message and keeps the order when the move is refused', async () => {
    const backlog = setup()
    // No free position between B (20) and the sprint task (21): the API refuses with 409.
    backlog.backend.backlogs[ALPHA.id].find((task) => task.id === 111)!.backlogPosition = 21
    const wrapper = await openBacklog()
    await check(wrapper, 'backlog-include-active-sprint', true)
    expect(rowIds(wrapper)).toEqual([101, 102, 111, 103, 104])

    await drag(wrapper, 104, 111)

    expect(puts(backlog.calls)).toHaveLength(1)
    const error = wrapper.get('[data-testid="view-backlog"] [data-testid="backlog-move-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain('No room next to a task in an active sprint.')
    expect(rowIds(wrapper)).toEqual([101, 102, 111, 103, 104])
  })
})

describe('TASK 093: filters do not reposition hidden tasks', () => {
  it('sends only the moved task relative to a shown neighbour; hidden tasks keep their position', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()
    // Done task 110 and sprint task 111 are hidden.
    expect(rowIds(wrapper)).toEqual([101, 102, 103, 104])

    await drag(wrapper, 104, 102)

    expect(puts(backlog.calls).map((call) => call.body)).toEqual([{ beforeTaskId: 102 }])
    expect(position(backlog.backend, 110)).toBe(10)
    expect(position(backlog.backend, 111)).toBe(30)
    for (const id of [101, 102, 103]) {
      expect(position(backlog.backend, id)).toBe(alphaBacklog().find((task) => task.id === id)!.backlogPosition)
    }

    await check(wrapper, 'backlog-include-done', true)
    await check(wrapper, 'backlog-include-active-sprint', true)
    expect(rowIds(wrapper)).toEqual([101, 110, 104, 102, 111, 103])
  })
})

describe('TASK 093: right-click menu', () => {
  it('opens a menu with "Mettre en haut du backlog" and "Mettre à la fin du backlog"', async () => {
    setup()
    const wrapper = await openBacklog()
    expect(menu(wrapper).exists()).toBe(false)

    const prevented = await rightClick(wrapper, 103)

    expect(prevented).toBe(true)
    expect(menu(wrapper).exists()).toBe(true)
    expect(menu(wrapper).get('[data-testid="backlog-move-top"]').text()).toBe('Mettre en haut du backlog')
    expect(menu(wrapper).get('[data-testid="backlog-move-bottom"]').text()).toBe('Mettre à la fin du backlog')
  })

  it('moves the task to the top of the backlog', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()

    await rightClick(wrapper, 103)
    await menu(wrapper).get('[data-testid="backlog-move-top"]').trigger('click')
    await settle()

    expect(puts(backlog.calls)).toHaveLength(1)
    expect(new URL(puts(backlog.calls)[0].url, 'http://localhost').pathname).toBe('/api/tasks/103/backlog-position')
    expect(puts(backlog.calls)[0].body).toEqual({ position: 'top' })
    expect(rowIds(wrapper)).toEqual([103, 101, 102, 104])
    expect(menu(wrapper).exists()).toBe(false)
  })

  it('moves the task to the bottom of the backlog', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()

    await rightClick(wrapper, 101)
    await menu(wrapper).get('[data-testid="backlog-move-bottom"]').trigger('click')
    await settle()

    expect(puts(backlog.calls).map((call) => call.body)).toEqual([{ position: 'bottom' }])
    expect(new URL(puts(backlog.calls)[0].url, 'http://localhost').pathname).toBe('/api/tasks/101/backlog-position')
    expect(rowIds(wrapper)).toEqual([102, 103, 104, 101])
    expect(menu(wrapper).exists()).toBe(false)
  })

  it('offers no move for a task in an active sprint', async () => {
    const backlog = setup()
    const wrapper = await openBacklog()
    await check(wrapper, 'backlog-include-active-sprint', true)

    await rightClick(wrapper, 111)

    if (menu(wrapper).exists()) {
      for (const action of ['backlog-move-top', 'backlog-move-bottom']) {
        const button = menu(wrapper).find(`[data-testid="${action}"]`)
        if (button.exists()) {
          expect(button.attributes('disabled')).toBeDefined()
          await button.trigger('click')
          await settle()
        }
      }
    }

    expect(puts(backlog.calls)).toHaveLength(0)
    expect(rowIds(wrapper)).toEqual([101, 102, 111, 103, 104])
  })
})
