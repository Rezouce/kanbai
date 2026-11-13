import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from './testing/mountApp'
import { ALPHA, BETA, installAccountBackend, type FakeTeam } from './testing/fakeAccountBackend'

/**
 * TASK 126, revised by TASK 150: archiving a team deselects it (the server resets the preference),
 * but an archived team stays selectable from the "Équipes archivées" group of the switcher.
 *
 * - Preference reset by the archiving (GET /api/me/preferences answers null): the shell shows no
 *   team, the switcher is on "Aucune équipe" and the archived team is only offered in the
 *   <optgroup label="Équipes archivées">; team-invitation invites to choose a team.
 * - Preference on an archived team (chosen explicitly afterwards): the team stays selected, in
 *   consultation mode.
 */

const ARCHIVED_ALPHA: FakeTeam = { ...ALPHA, archived: true }

describe('équipe sélectionnée archivée (TASK 126, TASK 150)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('shows no selected team and invites to choose one once the archiving reset the preference', async () => {
    installAccountBackend({ selectedTeamId: null, teams: [ARCHIVED_ALPHA, BETA] })

    const { wrapper } = await mountApp()

    const header = wrapper.get('[data-testid="selected-team"]').text()
    expect(header).not.toContain(ALPHA.name)
    expect(header).not.toContain(BETA.name)

    const switcher = wrapper.get('[data-testid="team-switcher"]').element as HTMLSelectElement
    expect(switcher.value).toBe('')
    expect(switcher.selectedOptions[0]?.text).toBe('Aucune équipe')

    const archivedGroup = wrapper.get('[data-testid="team-switcher"] optgroup[label="Équipes archivées"]')
    expect(archivedGroup.findAll('option').map((option) => option.text())).toEqual([ALPHA.name])
    const activeOptions = wrapper
      .findAll('[data-testid="team-switcher"] > option')
      .map((option) => option.text())
    expect(activeOptions).toEqual(['Aucune équipe', BETA.name])

    const invitation = wrapper.get('[data-testid="team-invitation"]')
    expect(invitation.text()).toContain('Choisissez une équipe')
  })

  it('keeps a preference pointing to an archived team, in consultation mode', async () => {
    installAccountBackend({ selectedTeamId: ARCHIVED_ALPHA.id, teams: [ARCHIVED_ALPHA, BETA] })

    const { wrapper } = await mountApp()

    expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(ALPHA.name)
    expect((wrapper.get('[data-testid="team-switcher"]').element as HTMLSelectElement).value).toBe(String(ALPHA.id))
    expect(wrapper.get('[data-testid="selected-team-archived"]').text()).toContain('archivée')
    expect(wrapper.find('[data-testid="team-invitation"]').exists()).toBe(false)
  })

  it('does not invite to choose a team when an active team is selected', async () => {
    installAccountBackend({ selectedTeamId: BETA.id, teams: [ARCHIVED_ALPHA, BETA] })

    const { wrapper } = await mountApp()

    expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    expect((wrapper.get('[data-testid="team-switcher"]').element as HTMLSelectElement).value).toBe(String(BETA.id))
    expect(wrapper.find('[data-testid="team-invitation"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="selected-team-archived"]').exists()).toBe(false)
  })

  it('removes the invitation once a team is chosen in the switcher', async () => {
    const { backend } = installAccountBackend({ selectedTeamId: null, teams: [ARCHIVED_ALPHA, BETA] })
    const { wrapper } = await mountApp()

    await wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
    await flushPromises()

    expect(backend.selectedTeamId).toBe(BETA.id)
    expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    expect(wrapper.find('[data-testid="team-invitation"]').exists()).toBe(false)
  })
})
