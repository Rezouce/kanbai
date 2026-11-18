import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend, type FakeBlockingBackend } from '../testing/fakeBlockingBackend'

/**
 * TASK 199, on the Kanban (/kanban):
 *
 * 1. A blocking refused with a known `code` is shown in French in the card, with the task title
 *    (BlockTaskAction knows it), not with the English server message.
 *
 * 2. Blocked card (Kanbai.md TASK 041, « Le blocage n'est pas une colonne » and « Le blocage
 *    remplace visuellement le statut actuel », rule recorded in §15): a blocked card stays in the
 *    column of its status, but the card itself shows the blocking instead of the status:
 *    - it has the class `kanban-card--blocked` and `data-blocked="true"` (distinct look); an
 *      unblocked card has neither (`data-blocked` absent or "false");
 *    - its first element is the badge [data-testid="kanban-card-blocked"] « Bloquée », before the title;
 *    - it never shows a status name (To do, In progress, Done) nor the Ready for work badge.
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

type Json = Record<string, unknown>

function task(id: number, title: string, status: string, options: { assignees?: unknown[]; blocked?: boolean; readyForWork?: boolean } = {}): Json {
  const { assignees = [], blocked = false, readyForWork = false } = options
  return taskDetail(id, {
    title,
    team: ALPHA,
    status,
    blocked,
    readyForWork,
    assignees,
    backlogPosition: id,
    actions: noActions(blockingActions(status, blocked, true)),
  })
}

function setup(tasks: Json[], blocking: Partial<FakeBlockingBackend> = {}) {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const taskBackend = installTaskBackend({
    details: Object.fromEntries(tasks.map((t) => [t.id as number, t])),
    activeSprintTaskIds: tasks.map((t) => t.id as number),
  })
  const fake = installBlockingBackend(taskBackend.backend, blocking)
  installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: tasks } } })
  return fake
}

const mounted: VueWrapper[] = []

async function open(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/kanban')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

function card(wrapper: VueWrapper, id: number) {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`)
}

function columnOf(wrapper: VueWrapper, id: number): string | undefined {
  return wrapper
    .findAll('[data-testid="kanban-column"]')
    .find((column) => column.find(`[data-testid="kanban-card"][data-task-id="${id}"]`).exists())
    ?.attributes('data-status')
}

describe('Kanban (TASK 199)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('shows a task_archived refusal of the blocking in French, with the task title', async () => {
    setup([task(7, 'Todo work', 'todo')], {
      blockRefusals: { 7: { status: 409, error: 'Task "Todo work" is archived: it is read only.', code: 'task_archived' } },
    })
    const wrapper = await open()

    await card(wrapper, 7).get('[data-testid="kanban-card-block"]').trigger('click')
    await flushPromises()
    await card(wrapper, 7).get('[data-testid="task-block-comment"]').setValue('Reason')
    await card(wrapper, 7).get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()

    expect(card(wrapper, 7).get('[data-testid="confirmed-action-error"]').text()).toBe(
      'La tâche « Todo work » est archivée : elle est en lecture seule.',
    )
  })

  it('shows the blocking in place of the status, the blocked card staying in its column', async () => {
    setup([
      task(8, 'Running work', 'in_progress', { assignees: [CAROL] }),
      task(10, 'Blocked work', 'in_progress', { assignees: [CAROL], blocked: true, readyForWork: true }),
    ])
    const wrapper = await open()

    const blockedCard = card(wrapper, 10)
    expect(columnOf(wrapper, 10)).toBe('in_progress')
    expect(blockedCard.classes()).toContain('kanban-card--blocked')
    expect(blockedCard.attributes('data-blocked')).toBe('true')
    const first = blockedCard.element.firstElementChild as HTMLElement
    expect(first.getAttribute('data-testid')).toBe('kanban-card-blocked')
    expect(first.textContent?.trim()).toBe('Bloquée')
    expect(blockedCard.find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
    expect(blockedCard.text()).not.toMatch(/To do|In progress|Done/)

    const runningCard = card(wrapper, 8)
    expect(runningCard.classes()).not.toContain('kanban-card--blocked')
    expect(runningCard.attributes('data-blocked') ?? 'false').toBe('false')
    expect(runningCard.find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
  })
})
