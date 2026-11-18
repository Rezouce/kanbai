import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 199 (decision TASK 148: PATCH /api/tasks/{id} only takes an existing `projectId`): the task
 * editor never announces the creation of a project. Typing an unknown name in
 * [data-testid="task-edit-project"] shows no [data-testid="project-new-hint"] (« sera créé »)
 * but [data-testid="project-unknown-hint"] « Projet inconnu : choisissez un projet existant ».
 */

type Json = Record<string, unknown>

const PROJECTS: Json[] = [
  { id: 30, name: 'Kanbai project', url: null, archived: false },
  { id: 31, name: 'Mobile app', url: null, archived: false },
]

const TEAM_TYPES: Record<number, Json[]> = {
  1: [{ taskType: { id: 50, name: 'Feature' }, requiredApprovals: 2, storyPointsRequired: false }],
}

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
}

async function openEditor(): Promise<VueWrapper> {
  installAccountBackend()
  installTaskBackend({
    projects: PROJECTS,
    teamTaskTypes: TEAM_TYPES,
    details: { 7: taskDetail(7, { title: 'Fix login', creator: CAROL, actions: noActions({ edit: true }) }) },
  })
  const { wrapper } = await mountApp('/tasks/7')
  await wrapper.get('[data-testid="action-edit"]').trigger('click')
  await settle()
  return wrapper
}

describe('task editor: no project creation (TASK 199)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('says an unknown project is unknown instead of announcing its creation', async () => {
    const wrapper = await openEditor()

    const input = wrapper.get('[data-testid="task-edit-project"] [data-testid="project-autocomplete-input"]')
    await input.trigger('focus')
    await input.setValue('Brand new project')
    await new Promise((resolve) => setTimeout(resolve, 350))
    await settle()

    const field = wrapper.get('[data-testid="task-edit-project"]')
    expect(field.find('[data-testid="project-new-hint"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('sera créé')
    expect(field.get('[data-testid="project-unknown-hint"]').text()).toContain('Projet inconnu : choisissez un projet existant')
  })
})
