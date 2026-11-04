import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintCapacityHistory from './SprintCapacityHistory.vue'

/**
 * TASK 047: SprintCapacityHistory.vue, the capacity of the team's last closed sprints.
 *
 * - Prop: sprints (the "sprints" of GET /api/teams/{id}/sprint-capacity-history, most recent
 *   first: { id, number, name, doneStoryPoints, notPlannedStoryPoints, ... }).
 * - Without sprint, nothing is rendered: no [data-testid="sprint-capacity-history"].
 * - Otherwise [data-testid="sprint-capacity-history"] holds one row per sprint, in the given order,
 *   [data-testid="capacity-sprint-<id>"] showing the sprint name, its capacity (done story points
 *   of the planned tasks) in [data-testid="capacity-done-<id>"] and, separately, its Not planned
 *   volume in [data-testid="capacity-not-planned-<id>"].
 */

const sprint = (id: number, doneStoryPoints: number, notPlannedStoryPoints: number) => ({
  id,
  number: id,
  name: `Sprint ${id} - Core`,
  startedAt: '2026-10-13T08:00:00.000+00:00',
  endedAt: '2026-10-27T08:00:00.000+00:00',
  doneStoryPoints,
  notPlannedStoryPoints,
})

describe('SprintCapacityHistory', () => {
  it('renders nothing without closed sprint', () => {
    const wrapper = mount(SprintCapacityHistory, { props: { sprints: [] } })

    expect(wrapper.find('[data-testid="sprint-capacity-history"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid^="capacity-sprint-"]').exists()).toBe(false)
  })

  it('lists each sprint in the given order', () => {
    const wrapper = mount(SprintCapacityHistory, {
      props: { sprints: [sprint(5, 12, 0), sprint(4, 9.5, 3), sprint(3, 0, 2)] },
    })

    expect(wrapper.find('[data-testid="sprint-capacity-history"]').exists()).toBe(true)
    const rows = wrapper.findAll('[data-testid^="capacity-sprint-"]')
    expect(rows.map((row) => row.attributes('data-testid'))).toEqual([
      'capacity-sprint-5',
      'capacity-sprint-4',
      'capacity-sprint-3',
    ])
    expect(rows[0].text()).toContain('Sprint 5 - Core')
  })

  it('shows the capacity and the Not planned volume separately', () => {
    const wrapper = mount(SprintCapacityHistory, { props: { sprints: [sprint(4, 9.5, 3)] } })

    expect(wrapper.get('[data-testid="capacity-done-4"]').text()).toContain('9.5')
    expect(wrapper.get('[data-testid="capacity-not-planned-4"]').text()).toContain('3')
  })

  it('shows up to the four sprints it is given', () => {
    const wrapper = mount(SprintCapacityHistory, {
      props: { sprints: [sprint(8, 1, 0), sprint(7, 2, 0), sprint(6, 3, 0), sprint(5, 4, 0)] },
    })

    expect(wrapper.findAll('[data-testid^="capacity-sprint-"]')).toHaveLength(4)
  })
})
