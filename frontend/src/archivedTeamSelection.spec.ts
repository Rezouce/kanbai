import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from './testing/mountApp'
import { ALPHA, BETA, installAccountBackend, type FakeTeam } from './testing/fakeAccountBackend'

/**
 * TASK 126: an archived team is never shown as the selected team.
 *
 * Scenario: the developer selected Alpha, Alpha was archived, the page is reloaded. Whether the
 * server already reset the preference (GET /api/me/preferences answers null) or still answers the
 * archived team's id, the shell shows one coherent state:
 * - selected-team (header) shows no team name;
 * - team-switcher (<select>) is on "Aucune équipe" (value "") and does not offer the archived team;
 * - team-invitation invites the developer to choose a team ("Choisissez une équipe").
 * The invitation is absent as soon as an active team is selected.
 */

const ARCHIVED_ALPHA: FakeTeam = { ...ALPHA, archived: true }

function expectNoTeamSelected(wrapper: VueWrapper): void {
  const header = wrapper.get('[data-testid="selected-team"]').text()
  expect(header).not.toContain(ALPHA.name)
  expect(header).not.toContain(BETA.name)

  const switcher = wrapper.get('[data-testid="team-switcher"]').element as HTMLSelectElement
  expect(switcher.value).toBe('')
  expect(switcher.selectedOptions[0]?.text).toBe('Aucune équipe')
  const options = wrapper.findAll('[data-testid="team-switcher"] option').map((option) => option.text())
  expect(options).not.toContain(ALPHA.name)

  const invitation = wrapper.get('[data-testid="team-invitation"]')
  expect(invitation.isVisible()).toBe(true)
  expect(invitation.text()).toContain('Choisissez une équipe')
}

describe('équipe sélectionnée archivée (TASK 126)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('shows no selected team and invites to choose one after reload, once the server reset the preference', async () => {
    installAccountBackend({ selectedTeamId: null, teams: [ARCHIVED_ALPHA, BETA] })

    const { wrapper } = await mountApp()

    expectNoTeamSelected(wrapper)
  })

  it('treats a preference still pointing to the archived team as no selection', async () => {
    installAccountBackend({ selectedTeamId: ARCHIVED_ALPHA.id, teams: [ARCHIVED_ALPHA, BETA] })

    const { wrapper } = await mountApp()

    expectNoTeamSelected(wrapper)
  })

  it('does not invite to choose a team when an active team is selected', async () => {
    installAccountBackend({ selectedTeamId: BETA.id, teams: [ARCHIVED_ALPHA, BETA] })

    const { wrapper } = await mountApp()

    expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    expect((wrapper.get('[data-testid="team-switcher"]').element as HTMLSelectElement).value).toBe(String(BETA.id))
    expect(wrapper.find('[data-testid="team-invitation"]').exists()).toBe(false)
  })

  it('removes the invitation once a team is chosen in the switcher', async () => {
    const { backend } = installAccountBackend({ selectedTeamId: ARCHIVED_ALPHA.id, teams: [ARCHIVED_ALPHA, BETA] })
    const { wrapper } = await mountApp()

    await wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
    await flushPromises()

    expect(backend.selectedTeamId).toBe(BETA.id)
    expect(wrapper.get('[data-testid="selected-team"]').text()).toContain(BETA.name)
    expect(wrapper.find('[data-testid="team-invitation"]').exists()).toBe(false)
  })
})
