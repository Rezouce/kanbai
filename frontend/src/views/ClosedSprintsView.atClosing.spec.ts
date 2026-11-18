import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from '../testing/fakeAccountBackend'
import {
  closedSprintDetail,
  closedSprintItem,
  closedSprintSummary,
  installClosedSprintBackend,
} from '../testing/fakeClosedSprintBackend'
import { installTaskFilterOptionsBackend } from '../testing/fakeTaskFilterOptionsBackend'
import { sessionViewFilters } from '../api/taskFilters'

/**
 * TASK 193: on the closed sprints screen (/sprints/closed), each row of an opened sprint shows the
 * title, the project and the assignees frozen when the sprint was closed (item.atClosing of
 * GET /api/sprints/{id}: {title, project: {id, name}, assignees: [DeveloperSummary]}), never the
 * current ones of the task (item.task), which only serves the link to the task detail.
 *
 * DOM contract, inside `closed-sprint-item-<taskId>`:
 * - the link to the detail (<a href="/tasks/<taskId>">) shows atClosing.title;
 * - `item-project-<taskId>` shows atClosing.project.name;
 * - `item-assignees-<taskId>` shows the names of atClosing.assignees, in order.
 */

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.unstubAllGlobals()
  sessionViewFilters.clear()
  sessionStorage.clear()
})

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  installClosedSprintBackend({
    lists: { [ALPHA.id]: [closedSprintSummary(21, { name: 'Sprint 21' })] },
    sprints: {
      21: closedSprintDetail(21, [
        {
          ...closedSprintItem(5, {
            task: {
              title: 'Renamed after closing',
              project: { id: 31, name: 'Current project' },
              assignees: [{ id: 9, name: 'Carol', avatar: null }],
            },
          }),
          atClosing: {
            title: 'Title at closing',
            project: { id: 30, name: 'Frozen project' },
            assignees: [
              { id: 7, name: 'Bob', avatar: null },
              { id: 1, name: 'Alice', avatar: null },
            ],
          },
        },
      ]),
    },
  })
  installTaskFilterOptionsBackend()
}

describe('closed sprints: values frozen at the closing (TASK 193)', () => {
  it('shows the title, project and assignees frozen at the closing, and links to the task', async () => {
    setup()
    const { wrapper } = await mountApp('/sprints/closed')
    mounted.push(wrapper)
    await settle()

    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()
    await vi.waitFor(() => expect(wrapper.find('[data-testid="closed-sprint-item-5"]').exists()).toBe(true))

    const row = wrapper.get('[data-testid="closed-sprint-item-5"]')
    const link = row.get('a[href="/tasks/5"]')
    expect(link.text()).toBe('Title at closing')
    expect(row.get('[data-testid="item-project-5"]').text()).toContain('Frozen project')
    const assignees = row.get('[data-testid="item-assignees-5"]').text()
    expect(assignees).toContain('Bob')
    expect(assignees).toContain('Alice')
    expect(assignees.indexOf('Bob')).toBeLessThan(assignees.indexOf('Alice'))

    expect(row.text()).not.toContain('Renamed after closing')
    expect(row.text()).not.toContain('Current project')
    expect(row.text()).not.toContain('Carol')
  })
})
