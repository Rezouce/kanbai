import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend, type FakeBlockingBackend } from '../testing/fakeBlockingBackend'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 098: blocking a task from the Kanban (/kanban).
 *
 * The task, blocking and Kanban fakes share the same task objects: POST /api/tasks/{id}/block
 * changes them in place, so the next GET /api/teams/{id}/kanban shows the card blocked.
 *
 * DOM contract on top of KanbanView.spec.ts:
 * - each card of a task that can be blocked (To do or In progress, not blocked: the Kanban only
 *   shows the active sprint) has a trigger [data-testid="kanban-card-block"]; Done cards and
 *   blocked cards have none;
 * - the trigger opens, inside the card, the same ConfirmedAction prompt as the task detail:
 *   [data-testid="confirm-dialog"] listing consequencesOf('block', {taskTitle}), a mandatory
 *   comment [data-testid="task-block-comment"], [data-testid="confirm-dialog-confirm"] disabled
 *   while the comment is blank, [data-testid="confirm-dialog-cancel"];
 * - confirming sends ONE POST /api/tasks/{id}/block {"comment"}, then the board is reloaded: the
 *   card shows [data-testid="kanban-card-blocked"], stays in its column, and does NOT show the
 *   blocking comment (the comment is only in the detail and the history);
 * - a refusal shows the API message in [data-testid="confirmed-action-error"] in the card.
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

type Json = Record<string, unknown>

function task(id: number, title: string, status: string, options: { assignees?: unknown[]; blocked?: boolean } = {}): Json {
  const { assignees = [], blocked = false } = options
  return taskDetail(id, {
    title,
    team: ALPHA,
    status,
    blocked,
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

async function openBlockDialog(wrapper: VueWrapper, id: number): Promise<void> {
  await card(wrapper, id).get('[data-testid="kanban-card-block"]').trigger('click')
  await flushPromises()
  expect(card(wrapper, id).find('[data-testid="confirm-dialog"]').exists()).toBe(true)
}

describe('blocking from the Kanban (TASK 098)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('offers the blocking on To do and In progress cards only', async () => {
    setup([
      task(7, 'Todo work', 'todo'),
      task(8, 'Running work', 'in_progress', { assignees: [CAROL] }),
      task(9, 'Finished work', 'done', { assignees: [CAROL] }),
      task(10, 'Blocked work', 'in_progress', { assignees: [CAROL], blocked: true }),
    ])
    const wrapper = await open()

    expect(card(wrapper, 7).find('[data-testid="kanban-card-block"]').exists()).toBe(true)
    expect(card(wrapper, 8).find('[data-testid="kanban-card-block"]').exists()).toBe(true)
    expect(card(wrapper, 9).find('[data-testid="kanban-card-block"]').exists()).toBe(false)
    expect(card(wrapper, 10).find('[data-testid="kanban-card-block"]').exists()).toBe(false)
  })

  it.each([
    [7, 'todo'],
    [8, 'in_progress'],
  ])('blocks card %i (%s) with a comment, the card stays in its column without the comment', async (id, status) => {
    const blocking = setup([task(7, 'Todo work', 'todo'), task(8, 'Running work', 'in_progress', { assignees: [CAROL] })])
    const wrapper = await open()

    await openBlockDialog(wrapper, id)
    expect(blocking.calls).toEqual([])
    await card(wrapper, id).get('[data-testid="task-block-comment"]').setValue('Waiting for the API key')
    await card(wrapper, id).get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()

    expect(blocking.calls).toEqual([{ method: 'POST', url: `/api/tasks/${id}/block`, body: { comment: 'Waiting for the API key' } }])
    expect(card(wrapper, id).find('[data-testid="kanban-card-blocked"]').exists()).toBe(true)
    expect(card(wrapper, id).find('[data-testid="kanban-card-block"]').exists()).toBe(false)
    expect(card(wrapper, id).find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(card(wrapper, id).text()).not.toContain('Waiting for the API key')
    expect(columnOf(wrapper, id)).toBe(status)
  })

  it('lists the consequences and requires a non-blank comment', async () => {
    const blocking = setup([task(7, 'Todo work', 'todo')])
    const wrapper = await open()

    await openBlockDialog(wrapper, 7)
    expect(card(wrapper, 7).findAll('[data-testid="confirm-dialog-consequence"]').map((c) => c.text())).toEqual(
      consequencesOf('block', { taskTitle: 'Todo work' }),
    )
    const confirm = () => card(wrapper, 7).get('[data-testid="confirm-dialog-confirm"]')
    expect(confirm().attributes('disabled')).toBeDefined()

    await card(wrapper, 7).get('[data-testid="task-block-comment"]').setValue('   ')
    expect(confirm().attributes('disabled')).toBeDefined()
    await confirm().trigger('click')
    await flushPromises()
    expect(blocking.calls).toEqual([])

    await card(wrapper, 7).get('[data-testid="task-block-comment"]').setValue('Reason')
    expect(confirm().attributes('disabled')).toBeUndefined()
  })

  it('cancels without any request', async () => {
    const blocking = setup([task(7, 'Todo work', 'todo')])
    const wrapper = await open()

    await openBlockDialog(wrapper, 7)
    await card(wrapper, 7).get('[data-testid="task-block-comment"]').setValue('Reason')
    await card(wrapper, 7).get('[data-testid="confirm-dialog-cancel"]').trigger('click')
    await flushPromises()

    expect(blocking.calls).toEqual([])
    expect(card(wrapper, 7).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
  })

  it('shows the API refusal in the card and leaves it unblocked', async () => {
    setup([task(7, 'Todo work', 'todo')], { blockRefusals: { 7: { status: 409, error: 'Task "Todo work" is already blocked.' } } })
    const wrapper = await open()

    await openBlockDialog(wrapper, 7)
    await card(wrapper, 7).get('[data-testid="task-block-comment"]').setValue('Reason')
    await card(wrapper, 7).get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()

    expect(card(wrapper, 7).get('[data-testid="confirmed-action-error"]').text()).toContain('Task "Todo work" is already blocked.')
    expect(card(wrapper, 7).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
  })
})
