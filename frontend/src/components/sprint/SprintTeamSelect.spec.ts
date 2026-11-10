import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SprintTeamSelect from './SprintTeamSelect.vue'

/**
 * TASK 044: SprintTeamSelect.vue, the team dropdown of the sprint start (to be created).
 *
 * - Props: options (SprintTeamOption[] from frontend/src/api/sprints.ts, in server order),
 *   modelValue (team id or null). Emits update:modelValue with the chosen team id (a number).
 * - A <select data-testid="sprint-team-select"> whose first option is a disabled placeholder
 *   (value "", text "Choisir une équipe"), selected while modelValue is null: no team is chosen
 *   automatically, even when there is a single option or the developer belongs to a team.
 * - The developer's teams (member: true) are in <optgroup label="Mes équipes">, listed before
 *   <optgroup label="Autres équipes">; an empty group is not rendered. Server order is kept inside
 *   each group. Option value = team id, text = team name.
 * - A team that already has an active sprint is listed but disabled, its text suffixed with
 *   " (sprint en cours)".
 */

const options = [
  { id: 4, name: 'Core', member: true, hasActiveSprint: false },
  { id: 9, name: 'Web', member: true, hasActiveSprint: true },
  { id: 2, name: 'Data', member: false, hasActiveSprint: false },
]

describe('SprintTeamSelect', () => {
  it('starts on a disabled placeholder: no team is selected automatically', () => {
    const wrapper = mount(SprintTeamSelect, { props: { options, modelValue: null } })

    const select = wrapper.get('[data-testid="sprint-team-select"]').element as HTMLSelectElement
    expect(select.value).toBe('')
    const placeholder = select.options[0]
    expect(placeholder.value).toBe('')
    expect(placeholder.textContent?.trim()).toBe('Choisir une équipe')
    expect(placeholder.disabled).toBe(true)
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  })

  it('does not pre-select the only team offered', () => {
    const wrapper = mount(SprintTeamSelect, { props: { options: [options[0]], modelValue: null } })

    expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('')
  })

  it('lists my teams first, then the other teams, in server order', () => {
    const wrapper = mount(SprintTeamSelect, { props: { options, modelValue: null } })

    const groups = wrapper.findAll('optgroup')
    expect(groups.map((group) => group.attributes('label'))).toEqual(['Mes équipes', 'Autres équipes'])
    expect(groups[0].findAll('option').map((option) => option.attributes('value'))).toEqual(['4', '9'])
    expect(groups[1].findAll('option').map((option) => option.text())).toEqual(['Data'])
  })

  it('does not render an empty group', () => {
    const wrapper = mount(SprintTeamSelect, { props: { options: [options[2]], modelValue: null } })

    expect(wrapper.findAll('optgroup').map((group) => group.attributes('label'))).toEqual(['Autres équipes'])
  })

  it('disables a team that already has an active sprint', () => {
    const wrapper = mount(SprintTeamSelect, { props: { options, modelValue: null } })

    const busy = wrapper.get('option[value="9"]')
    expect((busy.element as HTMLOptionElement).disabled).toBe(true)
    expect(busy.text()).toBe('Web (sprint en cours)')
    expect((wrapper.get('option[value="2"]').element as HTMLOptionElement).disabled).toBe(false)
  })

  it('emits the chosen team id as a number', async () => {
    const wrapper = mount(SprintTeamSelect, { props: { options, modelValue: null } })

    await wrapper.get('select').setValue('2')

    expect(wrapper.emitted('update:modelValue')).toEqual([[2]])
  })

  it('shows the team given by modelValue', () => {
    const wrapper = mount(SprintTeamSelect, { props: { options, modelValue: 4 } })

    expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('4')
  })
})
