import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import {
  ALICE,
  CAROL,
  editRefusalMessages,
  installTaskBackend,
  noActions,
  taskDetail,
  type FakeTaskBackend,
} from '../testing/fakeTaskBackend'

/**
 * TASK 148: changing the project and the type of a task from its detail page (Kanbai.md TASK 031:
 * "un changement de projet conserve les approvals", "un changement de type conserve les approvals
 * et les réévalue"; backend covered by tests/Functional/ApprovalResetRules/ApprovalResetRulesApiTest.php).
 *
 * UI contract (TaskContentEditor, opened by action-edit, itself offered only when actions.edit):
 * - [data-testid="task-edit-project"] holds a ProjectAutocomplete (input
 *   [data-testid="project-autocomplete-input"]) prefilled with the current project name; the
 *   suggestions are the ACTIVE existing projects (GET /api/projects?q=). The PATCH only accepts an
 *   existing project (`projectId`, no `projectName`): a typed name that was not picked from the
 *   suggestions (and is not the current project) is refused in the editor, in a [role="alert"],
 *   without any PATCH;
 * - select[data-testid="task-edit-type"]: the types associated with the team of the task
 *   (GET /api/teams/{teamId}/task-types), the current type selected;
 * - task-edit-save sends ONE PATCH with the loaded `version` and only the changed fields: a new
 *   project -> `projectId`, a new type -> `typeId` (never the unchanged ones, TASK 153);
 * - on success the task is reloaded: task-detail-project / task-detail-type, the approvals and the
 *   Ready for work tag follow the backend; a refusal (409 active sprint, 422 type not associated /
 *   archived project) shows the backend message in a [role="alert"] and keeps the editor open.
 */

type Json = Record<string, unknown>

const PROJECTS: Json[] = [
  { id: 30, name: 'Kanbai project', url: null, archived: false },
  { id: 31, name: 'Mobile app', url: null, archived: false },
  { id: 32, name: 'Legacy portal', url: null, archived: true },
]

/** Types of team 1 (Équipe Alpha): Feature (current, 2 approvals), Bug (2), Epic (3). */
const TEAM_TYPES: Record<number, Json[]> = {
  1: [
    { taskType: { id: 50, name: 'Feature' }, requiredApprovals: 2, storyPointsRequired: false },
    { taskType: { id: 51, name: 'Bug' }, requiredApprovals: 2, storyPointsRequired: false },
    { taskType: { id: 52, name: 'Epic' }, requiredApprovals: 3, storyPointsRequired: false },
  ],
}

/** A Ready for work task of the backlog: 2 approvals out of 2. */
const readyTask = (overrides: Json = {}) =>
  taskDetail(7, {
    title: 'Fix login',
    version: 4,
    readyForWork: true,
    approvals: [ALICE, CAROL],
    approvalCount: 2,
    requiredApprovals: 2,
    creator: CAROL,
    actions: noActions({ edit: true }),
    ...overrides,
  })

function setup(backend: Partial<FakeTaskBackend>) {
  installAccountBackend()
  return installTaskBackend({ projects: PROJECTS, teamTaskTypes: TEAM_TYPES, ...backend })
}

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
}

async function openEditor(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="action-edit"]').trigger('click')
  await settle()
}

function projectInput(wrapper: VueWrapper) {
  return wrapper.get('[data-testid="task-edit-project"] [data-testid="project-autocomplete-input"]')
}

/** Types a project name and waits for the debounced search of ProjectAutocomplete. */
async function typeProject(wrapper: VueWrapper, name: string): Promise<void> {
  await projectInput(wrapper).setValue(name)
  await new Promise((resolve) => setTimeout(resolve, 250))
  await settle()
}

async function pickProject(wrapper: VueWrapper, name: string): Promise<void> {
  await typeProject(wrapper, name)
  const suggestion = wrapper.findAll('[data-testid="task-edit-project"] [data-testid="project-suggestion"]').find((item) => item.text() === name)
  expect(suggestion, `suggestion ${name}`).toBeDefined()
  await suggestion!.trigger('mousedown')
  await settle()
}

async function save(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="task-edit-save"]').trigger('click')
  await settle()
}

function patches(calls: Array<{ method: string; url: string; body?: unknown }>) {
  return calls.filter((call) => call.method === 'PATCH')
}

function alerts(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[role="alert"]').map((alert) => alert.text())
}

function typeSelect(wrapper: VueWrapper) {
  return wrapper.get('[data-testid="task-edit-type"]')
}

describe('changing the project and the type of a task (TASK 148)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('prefills the current project and offers the types of the team of the task, the current one selected', async () => {
    const { calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')

    await openEditor(wrapper)

    expect((projectInput(wrapper).element as HTMLInputElement).value).toBe('Kanbai project')
    expect(calls.some((call) => call.method === 'GET' && call.url === '/api/teams/1/task-types')).toBe(true)
    const options = typeSelect(wrapper).findAll('option').map((option) => option.text())
    expect(options).toEqual(expect.arrayContaining(['Feature', 'Bug', 'Epic']))
    expect((typeSelect(wrapper).element as HTMLSelectElement).value).toBe('50')
  })

  it('suggests only the active projects', async () => {
    setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    await typeProject(wrapper, 'a')

    const suggestions = wrapper.findAll('[data-testid="task-edit-project"] [data-testid="project-suggestion"]').map((item) => item.text())
    expect(suggestions).toContain('Mobile app')
    expect(suggestions).not.toContain('Legacy portal')
  })

  it('moves a Ready task to another project: PATCH with only projectId, approvals and Ready kept, project shown', async () => {
    const { calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    await pickProject(wrapper, 'Mobile app')
    await save(wrapper)

    expect(patches(calls)).toHaveLength(1)
    expect(patches(calls)[0].url).toBe('/api/tasks/7')
    expect(patches(calls)[0].body).toEqual({ version: 4, projectId: 31 })
    expect(alerts(wrapper)).toEqual([])
    expect(wrapper.get('[data-testid="task-detail-project"]').text()).toBe('Mobile app')
    expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('2 / 2')
    expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(true)
  })

  it('changes the type of a Ready task: PATCH with only typeId, approvals kept and readiness re-evaluated', async () => {
    const { calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    await typeSelect(wrapper).setValue('52')
    await save(wrapper)

    expect(patches(calls)).toHaveLength(1)
    expect(patches(calls)[0].body).toEqual({ version: 4, typeId: 52 })
    expect(alerts(wrapper)).toEqual([])
    expect(wrapper.get('[data-testid="task-detail-type"]').text()).toBe('Epic')
    // 2 approvals kept, the Epic type of the team requires 3: no longer Ready for work.
    expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('2 / 3')
    expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(false)
  })

  it('changes the project, then the type, each PATCH carrying only the changed field', async () => {
    const { calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')

    await openEditor(wrapper)
    await pickProject(wrapper, 'Mobile app')
    await save(wrapper)
    await openEditor(wrapper)
    await typeSelect(wrapper).setValue('51')
    await save(wrapper)

    expect(patches(calls).map((call) => call.body)).toEqual([
      { version: 4, projectId: 31 },
      { version: 5, typeId: 51 },
    ])
    expect(wrapper.get('[data-testid="task-detail-project"]').text()).toBe('Mobile app')
    expect(wrapper.get('[data-testid="task-detail-type"]').text()).toBe('Bug')
    expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('2 / 2')
  })

  it('does not send the project or the type when they are left unchanged', async () => {
    const { calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
    await save(wrapper)

    expect(patches(calls)[0].body).toEqual({ version: 4, storyPoints: 8 })
  })

  it('refuses a project name that was not picked among the existing projects, without any PATCH', async () => {
    const { calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    await typeProject(wrapper, 'Brand new project')
    await save(wrapper)

    expect(patches(calls)).toEqual([])
    expect(alerts(wrapper).length).toBeGreaterThan(0)
    expect(wrapper.find('[data-testid="task-edit-save"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="task-detail-project"]').text()).toBe('Kanbai project')
  })

  it('shows the 409 of a task that entered an active sprint, keeping the editor open', async () => {
    const { backend, calls } = setup({ details: { 7: readyTask() } })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    backend.activeSprintTaskIds.push(7)
    await typeSelect(wrapper).setValue('51')
    await save(wrapper)

    expect(patches(calls)).toHaveLength(1)
    expect(alerts(wrapper).some((alert) => alert.includes(editRefusalMessages.activeSprint('Fix login')))).toBe(true)
    expect(wrapper.find('[data-testid="task-edit-save"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="task-detail-type"]').text()).toBe('Feature')
  })

  it('shows the 422 of a type that is no longer associated with the team', async () => {
    const teamTypes: Record<number, Json[]> = { 1: [...TEAM_TYPES[1]] }
    const { backend } = setup({ details: { 7: readyTask() }, teamTaskTypes: teamTypes })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    // The association is removed by somebody else after the editor loaded the types.
    backend.teamTaskTypes![1] = TEAM_TYPES[1].filter((entry) => (entry.taskType as { id: number }).id !== 52)
    await typeSelect(wrapper).setValue('52')
    await save(wrapper)

    expect(alerts(wrapper).some((alert) => alert.includes(editRefusalMessages.typeNotAssociated('#52', 'Équipe Alpha')))).toBe(true)
    expect(wrapper.find('[data-testid="task-edit-save"]').exists()).toBe(true)
  })

  it('shows the 422 of a project archived after it was picked', async () => {
    const projects = PROJECTS.map((project) => ({ ...project }))
    setup({ details: { 7: readyTask() }, projects })
    const { wrapper } = await mountApp('/tasks/7')
    await openEditor(wrapper)

    await pickProject(wrapper, 'Mobile app')
    projects[1].archived = true
    await save(wrapper)

    expect(alerts(wrapper).some((alert) => alert.includes(editRefusalMessages.archivedProject('Mobile app')))).toBe(true)
    expect(wrapper.get('[data-testid="task-detail-project"]').text()).toBe('Kanbai project')
  })

  it('offers no project or type control when actions.edit is false', async () => {
    setup({ details: { 7: readyTask({ actions: noActions({ edit: false }) }) }, activeSprintTaskIds: [7] })
    const { wrapper } = await mountApp('/tasks/7')

    expect(wrapper.find('[data-testid="action-edit"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="task-edit-project"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="task-edit-type"]').exists()).toBe(false)
  })
})
