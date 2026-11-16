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
 * TASK 168: on the closed sprints screen (/sprints/closed), the type filter applies to the type the
 * task had when it entered the sprint (occurrence.typeAtEntry). GET /api/sprints/{id} lists those
 * types in "types" ({id, name}, deleted types included, whatever the filters). Once a sprint is
 * opened, the type group of the filter bar offers them next to the types of GET /api/task-types
 * (each once): a type deleted since (« Bugfix », absent from /api/task-types) can be selected.
 */

const FEATURE = { id: 50, name: 'Feature' }
const BUGFIX = { id: 77, name: 'Bugfix' }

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
  const closed = installClosedSprintBackend({
    lists: { [ALPHA.id]: [closedSprintSummary(21, { name: 'Sprint 21' })] },
    sprints: {
      21: closedSprintDetail(
        21,
        [
          closedSprintItem(5, { task: { title: 'Entered as Bugfix', type: FEATURE }, occurrence: { typeAtEntry: BUGFIX } }),
          closedSprintItem(6, { task: { title: 'Feature', type: FEATURE }, occurrence: { typeAtEntry: FEATURE } }),
        ],
        { types: [BUGFIX, FEATURE] },
      ),
    },
  })
  installTaskFilterOptionsBackend({ types: [FEATURE] })
  return closed
}

function typeChoices(wrapper: VueWrapper): string[] {
  return wrapper
    .get('[data-testid="view-closed-sprints"] [data-testid="task-filter-group-type"]')
    .findAll('input[type="checkbox"]')
    .map((input) => input.attributes('data-testid') as string)
}

describe('closed sprints: type at entry (TASK 168)', () => {
  it('offers the types at entry of the opened sprint, deleted ones included, each once', async () => {
    setup()
    const { wrapper } = await mountApp('/sprints/closed')
    mounted.push(wrapper)
    await settle()
    expect(typeChoices(wrapper)).toEqual(['task-filter-type-50'])

    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()

    expect([...typeChoices(wrapper)].sort()).toEqual(['task-filter-type-50', 'task-filter-type-77'])
    expect(wrapper.get('[data-testid="item-type-5"]').text()).toContain('Bugfix')
  })

  it('filters the opened sprint on a deleted type at entry', async () => {
    const closed = setup()
    const { wrapper } = await mountApp('/sprints/closed')
    mounted.push(wrapper)
    await settle()
    await wrapper.get('[data-testid="closed-sprint-open-21"]').trigger('click')
    await settle()

    await wrapper.get('[data-testid="view-closed-sprints"] [data-testid="task-filter-type-77"]').trigger('click')
    await settle()

    const last = [...closed.calls].reverse().find((call) => /^\/api\/sprints\/21(\?|$)/.test(call.url))
    expect(new URL(last!.url, 'http://localhost').searchParams.getAll('type')).toEqual(['77'])
  })
})
