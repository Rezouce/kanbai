import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SprintStartValidation from './SprintStartValidation.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'

/**
 * TASK 138: SprintStartValidation.vue displays the results computed by the server
 * (POST /api/teams/{id}/sprint-start-validation, see
 * tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php) instead of applying
 * App\Domain\Sprint\SprintStartRule or App\Domain\Sprint\CapacityDeviation itself.
 *
 * Contract (replaces the props of TASK 049/111; teamName and sprintName are unchanged):
 * - items: { id, title, plannedStoryPoints: number | null,
 *            violation: 'not_ready_for_work' | 'missing_required_story_points' | null (the item's
 *              "violation" of the response),
 *            missingStoryPointsWarning: boolean (the task is in "missingStoryPoints.taskIds") }[].
 *   No readyForWork, estimatedStoryPoints or storyPointsRequired: the component cannot compute
 *   the rule.
 * - capacity (optional, absent or null = no capacity warning): { plannedStoryPoints,
 *   averageDoneStoryPoints, deviationPercent, warning } (the "capacity" of the response).
 *   averageDoneStoryPoints is no longer a prop.
 * - [data-testid="start-violation-<id>"] (data-violation = the violation, French message of
 *   TASK 112) for each item with a violation; [data-testid="sprint-missing-sp-warning"] lists the
 *   titles of the items with missingStoryPointsWarning, in order, with its checkbox.
 * - [data-testid="sprint-start"] is disabled while an item has a violation or while the warning
 *   is not confirmed.
 * - The confirmation lists consequencesOf('start-sprint', {..., taskCount, plannedStoryPoints:
 *   sum of the items' planned values (null = 0)}), then 'missing-story-points' {taskTitles}, then,
 *   when capacity.warning, consequencesOf('capacity-warning', {deviationPercent:
 *   capacity.deviationPercent, plannedStoryPoints: capacity.plannedStoryPoints,
 *   averageDoneStoryPoints: capacity.averageDoneStoryPoints}): the values of the server as is.
 */

const NOW = new Date(2026, 10, 10, 14, 30)

type Violation = 'not_ready_for_work' | 'missing_required_story_points' | null

const item = (
  id: number,
  plannedStoryPoints: number | null = 3,
  violation: Violation = null,
  missingStoryPointsWarning = false,
) => ({ id, title: `Task ${id}`, plannedStoryPoints, violation, missingStoryPointsWarning })

const baseProps = { teamName: 'Équipe Alpha', sprintName: 'Sprint 4 - Équipe Alpha' }

type Wrapper = ReturnType<typeof mount>

const startButton = (wrapper: Wrapper) => wrapper.get('[data-testid="sprint-start"]')

const consequences = (wrapper: Wrapper): string[] =>
  wrapper.findAll('[data-testid="confirm-dialog-consequence"]').map((line) => line.text())

async function openPrompt(wrapper: Wrapper): Promise<void> {
  await startButton(wrapper).trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
})

afterEach(() => {
  vi.useRealTimers()
})

describe('SprintStartValidation: violations of the server (TASK 138)', () => {
  it('shows the violation sent by the server for each item', () => {
    const items = [item(1), item(2, 3, 'not_ready_for_work'), item(3, 0, 'missing_required_story_points')]
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items } })

    expect(wrapper.find('[data-testid="start-violation-1"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="start-violation-2"]').attributes('data-violation')).toBe('not_ready_for_work')
    expect(wrapper.get('[data-testid="start-violation-2"]').text()).toBe('Pas Ready for work : ne peut pas entrer dans le sprint.')
    // A planned value of 0 with a violation: the server is the reference.
    expect(wrapper.get('[data-testid="start-violation-3"]').attributes('data-violation')).toBe('missing_required_story_points')
    expect(wrapper.get('[data-testid="start-violation-3"]').text()).toBe(
      'Story points obligatoires : ne peut pas entrer dans le sprint.',
    )
    expect(startButton(wrapper).attributes('disabled')).toBeDefined()
  })

  it('shows no violation when the server sends none, whatever the planned values', () => {
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1, null), item(2, null)] } })

    expect(wrapper.find('[data-testid^="start-violation-"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="sprint-missing-sp-warning"]').exists()).toBe(false)
    expect(startButton(wrapper).attributes('disabled')).toBeUndefined()
  })

  it('lists the tasks the server flags without story points and requires a confirmation', async () => {
    // Task 2 has a planned value but the server flags it (e.g. no estimate): it is listed.
    const items = [item(1), item(2, 3, null, true), item(3, null, null, true)]
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items } })

    const warning = wrapper.get('[data-testid="sprint-missing-sp-warning"]')
    expect(warning.findAll('li').map((li) => li.text())).toEqual(['Task 2', 'Task 3'])
    expect(startButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)
    expect(startButton(wrapper).attributes('disabled')).toBeUndefined()

    await openPrompt(wrapper)
    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 3,
        plannedStoryPoints: 6,
        startsAt: NOW,
      }),
      ...consequencesOf('missing-story-points', { taskTitles: ['Task 2', 'Task 3'] }),
    ])

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('start')).toEqual([[true]])
  })

  it('a confirmation never overrides a violation of the server', async () => {
    const items = [item(1, 3, 'not_ready_for_work'), item(2, null, null, true)]
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items } })

    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)

    expect(startButton(wrapper).attributes('disabled')).toBeDefined()
  })
})

describe('SprintStartValidation: capacity check of the server (TASK 138)', () => {
  it('announces the deviation sent by the server, as is', async () => {
    // 6 + 5 = 11 against 20 would be 45 %: the server says 37, the screen says 37.
    const capacity = { plannedStoryPoints: 11, averageDoneStoryPoints: 20, deviationPercent: 37, warning: true }
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1, 6), item(2, 5)], capacity } })

    await openPrompt(wrapper)

    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 2,
        plannedStoryPoints: 11,
        startsAt: NOW,
      }),
      ...consequencesOf('capacity-warning', { deviationPercent: 37, plannedStoryPoints: 11, averageDoneStoryPoints: 20 }),
    ])
    expect(consequences(wrapper).join('\n')).not.toContain('45')
  })

  it('announces no capacity warning when the server sends none', async () => {
    // 6 + 5 = 11 against 1: a huge deviation, but no warning from the server.
    const capacity = { plannedStoryPoints: 11, averageDoneStoryPoints: 1, deviationPercent: 1000, warning: false }
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1, 6), item(2, 5)], capacity } })

    await openPrompt(wrapper)

    expect(consequences(wrapper)).toEqual(
      consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 2,
        plannedStoryPoints: 11,
        startsAt: NOW,
      }),
    )
  })

  it('lists every consequence in order when both warnings come from the server', async () => {
    const items = [item(1, 6), item(2, null, null, true)]
    const capacity = { plannedStoryPoints: 6, averageDoneStoryPoints: 20, deviationPercent: 70, warning: true }
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items, capacity } })
    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)

    await openPrompt(wrapper)

    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 2,
        plannedStoryPoints: 6,
        startsAt: NOW,
      }),
      ...consequencesOf('missing-story-points', { taskTitles: ['Task 2'] }),
      ...consequencesOf('capacity-warning', { deviationPercent: 70, plannedStoryPoints: 6, averageDoneStoryPoints: 20 }),
    ])
  })
})
