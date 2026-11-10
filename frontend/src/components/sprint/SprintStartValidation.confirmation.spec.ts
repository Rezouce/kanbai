import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SprintStartValidation from './SprintStartValidation.vue'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'

/**
 * TASK 111: the sprint start is a sensitive operation confirmed with ConfirmedAction.
 *
 * Contract of SprintStartValidation.vue (on top of TASK 049, see SprintStartValidation.spec.ts):
 * - New optional props: teamName (string), sprintName (the generated name "Sprint <n> - <team>",
 *   computed by the parent) and, since TASK 138, capacity ({ plannedStoryPoints,
 *   averageDoneStoryPoints, deviationPercent, warning } | null, the "capacity" of the
 *   sprint-start-validation response, which replaces the former averageDoneStoryPoints prop).
 *   Items: { id, title, plannedStoryPoints, violation, missingStoryPointsWarning } (TASK 138).
 * - [data-testid="sprint-start"] keeps its disabled rules; clicking it only opens the prompt of a
 *   ConfirmedAction ([data-testid="confirm-dialog"]): nothing is emitted yet.
 * - The prompt lists, in [data-testid="confirm-dialog-consequence"], exactly and in this order:
 *   consequencesOf('start-sprint', {teamName, sprintName, taskCount: number of items,
 *   plannedStoryPoints: total of the planned story points (null = 0), startsAt: now}),
 *   then, when tasks without story points are allowed (missingStoryPointsWarning), consequencesOf('missing-story-points',
 *   {taskTitles: their titles, in the order of the items}),
 *   then, when the server's capacity.warning is true, consequencesOf('capacity-warning',
 *   {deviationPercent, plannedStoryPoints, averageDoneStoryPoints} of capacity). The rule
 *   (strictly above 10 %, rounded percent) is checked by
 *   tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php.
 * - [data-testid="confirm-dialog-confirm"] emits start with the missing story points confirmation
 *   (boolean), once. [data-testid="confirm-dialog-cancel"] closes the prompt and emits nothing.
 */

const NOW = new Date(2026, 10, 10, 14, 30)

type Item = {
  id: number
  title: string
  plannedStoryPoints: number | null
  violation: 'not_ready_for_work' | 'missing_required_story_points' | null
  missingStoryPointsWarning: boolean
}

const item = (id: number, overrides: Partial<Item> = {}): Item => ({
  id,
  title: `Task ${id}`,
  plannedStoryPoints: 3,
  violation: null,
  missingStoryPointsWarning: false,
  ...overrides,
})

const baseProps = { teamName: 'Équipe Alpha', sprintName: 'Sprint 4 - Équipe Alpha', capacity: null }

type Wrapper = ReturnType<typeof mount>

const consequences = (wrapper: Wrapper): string[] =>
  wrapper.findAll('[data-testid="confirm-dialog-consequence"]').map((line) => line.text())

async function openPrompt(wrapper: Wrapper): Promise<void> {
  await wrapper.get('[data-testid="sprint-start"]').trigger('click')
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(NOW)
})

afterEach(() => {
  vi.useRealTimers()
})

describe('SprintStartValidation: confirmation of the start (TASK 111)', () => {
  it('opens a ConfirmedAction prompt instead of starting right away', async () => {
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1), item(2)] } })

    expect(wrapper.findComponent(ConfirmedAction).exists()).toBe(true)
    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)

    await openPrompt(wrapper)

    expect(wrapper.get('[data-testid="confirm-dialog"]').attributes('role')).toBe('dialog')
    expect(wrapper.emitted('start')).toBeUndefined()
  })

  it('announces the generated name, the number of tasks, the planned total and the start date and time', async () => {
    const items = [item(1, { plannedStoryPoints: 5 }), item(2, { plannedStoryPoints: 3 }), item(3, { plannedStoryPoints: 2 })]
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items } })

    await openPrompt(wrapper)

    expect(consequences(wrapper)).toEqual(
      consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 3,
        plannedStoryPoints: 10,
        startsAt: NOW,
      }),
    )
    const text = consequences(wrapper).join('\n')
    expect(text).toContain('Sprint 4 - Équipe Alpha')
    expect(text).toContain('3')
    expect(text).toContain('10')
    expect(text).toMatch(/10\/11\/2026/)
    expect(text).toMatch(/14[:h]30/)
  })

  it('emits start once the prompt is confirmed', async () => {
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1)] } })

    await openPrompt(wrapper)
    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()

    expect(wrapper.emitted('start')).toEqual([[false]])
    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
  })

  it('cancelling emits nothing and closes the prompt', async () => {
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1)] } })

    await openPrompt(wrapper)
    await wrapper.get('[data-testid="confirm-dialog-cancel"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(wrapper.emitted('start')).toBeUndefined()
  })

  it('lists the allowed tasks without story points with missing-story-points', async () => {
    const items = [
      item(1, { plannedStoryPoints: 4 }),
      item(2, { title: 'Logout link', plannedStoryPoints: null, missingStoryPointsWarning: true }),
      item(3, { title: 'Footer', plannedStoryPoints: null, missingStoryPointsWarning: true }),
    ]
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items } })
    await wrapper.get('[data-testid="sprint-missing-sp-confirm"]').setValue(true)

    await openPrompt(wrapper)

    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 3,
        plannedStoryPoints: 4,
        startsAt: NOW,
      }),
      ...consequencesOf('missing-story-points', { taskTitles: ['Logout link', 'Footer'] }),
    ])

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('start')).toEqual([[true]])
  })

  it('announces the capacity warning with the deviation in percent and emits only on confirmation', async () => {
    // Planned 6 + 5 = 11 against an average of 20: 45 % (computed by the server).
    const items = [item(1, { plannedStoryPoints: 6 }), item(2, { plannedStoryPoints: 5 })]
    const capacity = { plannedStoryPoints: 11, averageDoneStoryPoints: 20, deviationPercent: 45, warning: true }
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, capacity, items } })

    await openPrompt(wrapper)

    expect(consequences(wrapper)).toEqual([
      ...consequencesOf('start-sprint', {
        teamName: 'Équipe Alpha',
        sprintName: 'Sprint 4 - Équipe Alpha',
        taskCount: 2,
        plannedStoryPoints: 11,
        startsAt: NOW,
      }),
      ...consequencesOf('capacity-warning', { deviationPercent: 45, plannedStoryPoints: 11, averageDoneStoryPoints: 20 }),
    ])
    expect(consequences(wrapper).join('\n')).toContain('45')
    expect(wrapper.emitted('start')).toBeUndefined()

    await wrapper.get('[data-testid="confirm-dialog-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('start')).toEqual([[false]])
  })

  it('does not announce a capacity warning for a deviation of exactly 10 %', async () => {
    // The server answers no warning for exactly 10 % (SprintRuleResultsApiTest::testTheStartValidationCapacityFollowsTheThreshold).
    const items = [item(1, { plannedStoryPoints: 6 }), item(2, { plannedStoryPoints: 5 })]
    const capacity = { plannedStoryPoints: 11, averageDoneStoryPoints: 10, deviationPercent: 10, warning: false }
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, capacity, items } })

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

  it('lists every consequence in order when both warnings apply', async () => {
    const items = [
      item(1, { plannedStoryPoints: 6 }),
      item(2, { title: 'Logout link', plannedStoryPoints: null, missingStoryPointsWarning: true }),
    ]
    const capacity = { plannedStoryPoints: 6, averageDoneStoryPoints: 20, deviationPercent: 70, warning: true }
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, capacity, items } })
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
      ...consequencesOf('missing-story-points', { taskTitles: ['Logout link'] }),
      ...consequencesOf('capacity-warning', { deviationPercent: 70, plannedStoryPoints: 6, averageDoneStoryPoints: 20 }),
    ])
  })

  it('cannot open the prompt while a task is refused', async () => {
    const wrapper = mount(SprintStartValidation, { props: { ...baseProps, items: [item(1, { violation: 'not_ready_for_work' })] } })

    expect(wrapper.get('[data-testid="sprint-start"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-testid="sprint-start"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(wrapper.emitted('start')).toBeUndefined()
  })
})
