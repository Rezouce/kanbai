import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintClosingPreparation from './SprintClosingPreparation.vue'

/**
 * TASK 052 / 053, reworked by TASK 175: SprintClosingPreparation.vue, the sprint closing page
 * (first click on "Terminer sprint"). The closing rule (App\Domain\Sprint\SprintClosingRule) is
 * applied by the server only: the component shows the results of the last
 * POST /api/teams/{id}/active-sprint/closing-validation of the entries, which its parent passes.
 *
 * - Prop items: { id, title, assignees: developer summaries { id, name, avatar }, status: 'todo' | 'in_progress' | 'done',
 *   plannedStoryPoints: number | null, initialTotalStoryPoints: number | null }[] (from GET
 *   /api/teams/{id}/active-sprint/closing): only the tasks of the sprint, shown in the given order.
 * - Prop checks (optional, null = not checked yet): the items of the last closing-validation
 *   response reduced to { taskId, violations: string[], storyPointsModified: boolean,
 *   revisedTotalStoryPoints: number | null }.
 * - Each item is [data-testid="closing-item-<id>"] showing the title, the assignee names, and
 *   [data-testid="closing-status-<id>"] (status), [data-testid="closing-planned-<id>"] and
 *   [data-testid="closing-initial-<id>"] (the value, or "-" when null).
 * - Inputs (type number, empty = null): [data-testid="closing-done-<id>"] and
 *   [data-testid="closing-remaining-<id>"]. [data-testid="closing-revised-<id>"] shows the
 *   revisedTotalStoryPoints of the item's check, "-" when null or not checked (no local sum).
 * - Each violation of the item's check is a [data-testid="closing-violation-<id>"] element with
 *   data-violation = the code and its French label (closingViolationLabel()).
 * - The textarea [data-testid="closing-comment-<id>"] is shown when the item's check says
 *   storyPointsModified (absent otherwise).
 * - The mount (initial prefilled entries) and every edit (done, remaining, comment) emit change
 *   with the current entries, which the parent has the server check; there is no « check » button,
 *   the final action (slot actions) is enabled by the parent once the server accepts them.
 *   Entries: [{ taskId, doneStoryPoints, remainingStoryPoints, comment }] in the items order;
 *   comment is the trimmed text when the comment field is shown and the text is not blank, null
 *   otherwise (a comment made unnecessary by the server is not sent).
 * - While a check has violations, a hint asks to complete or correct the highlighted fields.
 * - [data-testid="sprint-closing-back"] emits back.
 */

const item = (id: number, overrides: Record<string, unknown> = {}) => ({
  id,
  title: `Task ${id}`,
  assignees: [] as { id: number; name: string; avatar: string | null }[],
  status: 'in_progress',
  plannedStoryPoints: 3,
  initialTotalStoryPoints: 5,
  ...overrides,
})

const check = (taskId: number, overrides: Partial<{ violations: string[]; storyPointsModified: boolean; revisedTotalStoryPoints: number | null }> = {}) => ({
  taskId,
  violations: [] as string[],
  storyPointsModified: false,
  revisedTotalStoryPoints: null as number | null,
  ...overrides,
})

/** The entries of the last component change event (not a native DOM change event bubbling to the root). */
const lastEntries = (wrapper: ReturnType<typeof mount>) => (wrapper.emitted('change') ?? []).filter((args) => Array.isArray(args[0])).at(-1)?.[0]
const HINT = 'Complétez ou corrigez les champs surlignés pour terminer le sprint.'
const violations = (wrapper: ReturnType<typeof mount>, id: number) =>
  wrapper.findAll(`[data-testid="closing-violation-${id}"]`).map((element) => element.attributes('data-violation'))

describe('SprintClosingPreparation', () => {
  it('shows the tasks of the sprint with their initial values', () => {
    const items = [
      item(1, { title: 'Login page', assignees: [{ id: 1, name: 'Alice', avatar: null }, { id: 2, name: 'Bob', avatar: '/api/developers/2/avatar?v=1' }], status: 'in_progress' }),
      item(2, { status: 'done', plannedStoryPoints: null, initialTotalStoryPoints: null }),
    ]
    const wrapper = mount(SprintClosingPreparation, { props: { items } })

    expect(wrapper.findAll('[data-testid^="closing-item-"]')).toHaveLength(2)
    const first = wrapper.get('[data-testid="closing-item-1"]')
    expect(first.text()).toContain('Login page')
    expect(first.text()).toContain('Alice')
    expect(first.text()).toContain('Bob')
    expect(wrapper.get('[data-testid="closing-status-1"]').text()).toContain('In progress')
    expect(wrapper.get('[data-testid="closing-planned-1"]').text()).toBe('3')
    expect(wrapper.get('[data-testid="closing-initial-1"]').text()).toBe('5')
    expect(wrapper.get('[data-testid="closing-status-2"]').text()).toContain('Done')
    expect(wrapper.get('[data-testid="closing-planned-2"]').text()).toBe('-')
    expect(wrapper.get('[data-testid="closing-initial-2"]').text()).toBe('-')
    expect(wrapper.get('[data-testid="closing-revised-1"]').text()).toBe('-')
  })

  it('starts the done value of a task still to do at 0, editable', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items: [item(1, { status: 'todo' }), item(2)] } })

    expect((wrapper.get('[data-testid="closing-done-1"]').element as HTMLInputElement).value).toBe('0')
    expect((wrapper.get('[data-testid="closing-done-2"]').element as HTMLInputElement).value).toBe('')
    // The prefilled value is sent to the server check right away.
    expect(lastEntries(wrapper)).toEqual([
      { taskId: 1, doneStoryPoints: 0, remainingStoryPoints: null, comment: null },
      { taskId: 2, doneStoryPoints: null, remainingStoryPoints: null, comment: null },
    ])

    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('5')
    expect(lastEntries(wrapper)).toEqual([
      { taskId: 1, doneStoryPoints: 0, remainingStoryPoints: 5, comment: null },
      { taskId: 2, doneStoryPoints: null, remainingStoryPoints: null, comment: null },
    ])

    await wrapper.get('[data-testid="closing-done-1"]').setValue('1')
    expect(lastEntries(wrapper)).toContainEqual({ taskId: 1, doneStoryPoints: 1, remainingStoryPoints: 5, comment: null })
  })

  it('computes no violation by itself', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items: [item(1), item(2, { status: 'done' })] } })

    // Empty values, a remaining 0 for a task not Done, a remaining for a Done task: not checked locally.
    expect(wrapper.find('[data-testid^="closing-violation-"]').exists()).toBe(false)
    await wrapper.get('[data-testid="closing-done-1"]').setValue('2')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('0')
    await wrapper.get('[data-testid="closing-remaining-2"]').setValue('1')

    expect(wrapper.find('[data-testid^="closing-violation-"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid^="closing-comment-"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="closing-revised-1"]').text()).toBe('-')
    expect(wrapper.text()).not.toContain(HINT)
  })

  it('shows the violations of the server in French and asks to correct the highlighted fields', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: {
        items: [item(1), item(2, { status: 'done' })],
        checks: [
          check(1, { violations: ['done_story_points_required', 'remaining_story_points_required'] }),
          check(2, { violations: ['remaining_story_points_not_zero'] }),
        ],
      },
    })

    expect(violations(wrapper, 1)).toEqual(['done_story_points_required', 'remaining_story_points_required'])
    expect(violations(wrapper, 2)).toEqual(['remaining_story_points_not_zero'])
    expect(wrapper.get('[data-testid="closing-violation-1"]').text()).toBe('Story points réalisés obligatoires.')
    expect(wrapper.text()).toContain(HINT)
  })

  it('shows the revised total of the server', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: { items: [item(1), item(2)], checks: [check(1, { revisedTotalStoryPoints: 10.5 }), check(2)] },
    })

    expect(wrapper.get('[data-testid="closing-revised-1"]').text()).toBe('10.5')
    expect(wrapper.get('[data-testid="closing-revised-2"]').text()).toBe('-')
  })

  it('asks for a comment when the server says the story points are modified, and sends it', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items: [item(1), item(2, { status: 'done' })] } })
    await wrapper.get('[data-testid="closing-done-1"]').setValue('3')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('2')
    await wrapper.get('[data-testid="closing-done-2"]').setValue('2')
    expect(wrapper.find('[data-testid="closing-comment-1"]').exists()).toBe(false)

    // 3 + 2 at an unchanged total of 5: only the server knows it is a modification.
    await wrapper.setProps({
      checks: [check(1, { storyPointsModified: true, violations: ['comment_required'], revisedTotalStoryPoints: 5 }), check(2)],
    })
    expect(wrapper.find('[data-testid="closing-comment-1"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="closing-comment-2"]').exists()).toBe(false)
    expect(violations(wrapper, 1)).toEqual(['comment_required'])
    expect(wrapper.text()).toContain(HINT)

    await wrapper.get('[data-testid="closing-comment-1"]').setValue('  Partly done ')
    expect(wrapper.emitted('change')?.at(-1)).toEqual([
      [
        { taskId: 1, doneStoryPoints: 3, remainingStoryPoints: 2, comment: 'Partly done' },
        { taskId: 2, doneStoryPoints: 2, remainingStoryPoints: null, comment: null },
      ],
    ])

    await wrapper.setProps({ checks: [check(1, { storyPointsModified: true, revisedTotalStoryPoints: 5 }), check(2)] })
    expect(violations(wrapper, 1)).toEqual([])
    expect(wrapper.text()).not.toContain(HINT)
    // The accepted check is no edit: the last entries sent still carry the comment.
    expect(lastEntries(wrapper)).toEqual([
      { taskId: 1, doneStoryPoints: 3, remainingStoryPoints: 2, comment: 'Partly done' },
      { taskId: 2, doneStoryPoints: 2, remainingStoryPoints: null, comment: null },
    ])
  })

  it('no longer sends a comment the server says is not needed', async () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: { items: [item(1)], checks: [check(1, { storyPointsModified: true, violations: ['comment_required'] })] },
    })
    await wrapper.get('[data-testid="closing-done-1"]').setValue('3')
    await wrapper.get('[data-testid="closing-remaining-1"]').setValue('5')
    await wrapper.get('[data-testid="closing-comment-1"]').setValue('Bigger')

    // The answer hides the comment field: the entries are emitted again without it, no edit needed.
    await wrapper.setProps({ checks: [check(1, { storyPointsModified: false })] })
    expect(wrapper.find('[data-testid="closing-comment-1"]').exists()).toBe(false)
    expect(lastEntries(wrapper)).toEqual([{ taskId: 1, doneStoryPoints: 3, remainingStoryPoints: 5, comment: null }])

    // An answer that changes nothing to the entries emits nothing more.
    const emitted = wrapper.emitted('change')?.length
    await wrapper.setProps({ checks: [check(1, { storyPointsModified: false, revisedTotalStoryPoints: 8 })] })
    expect(wrapper.emitted('change')?.length).toBe(emitted)

    await wrapper.get('[data-testid="closing-done-1"]').setValue('3.5')
    expect(lastEntries(wrapper)).toEqual([{ taskId: 1, doneStoryPoints: 3.5, remainingStoryPoints: 5, comment: null }])
  })

  it('goes back', async () => {
    const wrapper = mount(SprintClosingPreparation, { props: { items: [item(1)] } })

    await wrapper.get('[data-testid="sprint-closing-back"]').trigger('click')

    expect(wrapper.emitted('back')).toHaveLength(1)
  })

  it('highlights only the fields concerned, the messages being hidden from the screen', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: {
        items: [item(1), item(2), item(3)],
        checks: [
          check(1, { violations: ['done_story_points_required'] }),
          check(2, { violations: ['remaining_story_points_not_positive'] }),
          check(3, { violations: ['comment_required'], storyPointsModified: true }),
        ],
      },
    })
    const invalid = (testId: string) => wrapper.get(`[data-testid="${testId}"]`).attributes('aria-invalid') === 'true'

    expect([invalid('closing-done-1'), invalid('closing-remaining-1')]).toEqual([true, false])
    expect([invalid('closing-done-2'), invalid('closing-remaining-2')]).toEqual([false, true])
    expect([invalid('closing-done-3'), invalid('closing-remaining-3'), invalid('closing-comment-3')]).toEqual([false, false, true])
    // The French message is the tooltip of the field and its accessible description.
    const remaining = wrapper.get('[data-testid="closing-remaining-2"]')
    expect(remaining.attributes('title')).toBe('Les story points restants doivent être supérieurs à 0.')
    expect(wrapper.get(`#${remaining.attributes('aria-describedby')}`).text()).toBe(remaining.attributes('title'))
    for (const message of wrapper.findAll('[data-testid^="closing-violation-"]')) {
      expect(message.classes()).toContain('visually-hidden')
    }
  })

  it('shows no comment field for a task added during the sprint, even when its story points change', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: {
        items: [item(1, { plannedStoryPoints: null, addedAfterStart: true }), item(2)],
        checks: [check(1, { storyPointsModified: true }), check(2, { storyPointsModified: true })],
      },
    })

    expect(wrapper.find('[data-testid="closing-comment-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="closing-comment-2"]').exists()).toBe(true)
  })

  it('shows no comment field for a task planned without story points', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: {
        items: [item(1, { status: 'todo', plannedStoryPoints: null, initialTotalStoryPoints: null }), item(2)],
        checks: [check(1, { storyPointsModified: true }), check(2, { storyPointsModified: true })],
      },
    })

    expect(wrapper.find('[data-testid="closing-comment-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="closing-comment-2"]').exists()).toBe(true)
  })
})
