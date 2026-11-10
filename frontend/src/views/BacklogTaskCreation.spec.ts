import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { installProjectBackend } from '../testing/fakeProjectBackend'
import {
  backlogTask,
  installTaskCreationBackend,
  type FakeTaskCreationBackend,
} from '../testing/fakeTaskCreationBackend'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'

/**
 * TASK 085: task creation form in the backlog (/backlog). Fake API: src/testing/fakeTaskCreationBackend.ts
 * (POST /api/tasks, GET /api/teams/{id}/task-types, GET /api/teams/{id}/backlog), on top of
 * fakeAccountBackend (shell, GET /api/teams = active teams) and fakeProjectBackend (autocomplete).
 *
 * DOM contract (inside data-testid="view-backlog"):
 * - button `task-create-open` (« Nouvelle tâche ») opens the form `task-create-form`; nothing
 *   is sent before submission.
 * - fields:
 *   - `task-create-title`: text input (required, trimmed);
 *   - `task-create-project`: contains the ProjectAutocomplete of TASK 083 (input
 *     `project-autocomplete-input`); an existing project is picked from the suggestions or a new
 *     name is typed (sent as `projectName`: the backend reuses or creates the project; a picked
 *     project may be sent as `projectId` instead);
 *   - `task-create-team`: <select> of the ACTIVE teams (GET /api/teams), option value = team
 *     id, preselected on the team selected in the header (empty when none);
 *   - `task-create-type`: <select>, an empty first option then only the types associated with
 *     the chosen team (GET /api/teams/{id}/task-types), option value = type id; changing the
 *     team reloads the list and clears a type that is no longer offered;
 *   - `task-create-description` and `task-create-dod`: each contains a RichTextEditor (TASK
 *     086); empty = null (or absent) in the request. Adding an image / file there creates a
 *     draft first (TASK 113, BacklogTaskCreation.attachments.spec.ts); the rules below are
 *     those of a creation without image / file;
 *   - `task-create-story-points`: number input; empty = null (or absent), decimal >= 0 accepted.
 *   - no assignee field.
 * - `task-create-submit` sends POST /api/tasks {title, teamId, typeId, projectId | projectName,
 *   description, dod, storyPoints}. Client-side validation first: missing title, project, team
 *   or type, or negative story points -> nothing is sent and an error is shown under the field.
 * - errors under the fields: `task-create-error-title`, `task-create-error-project`,
 *   `task-create-error-team`, `task-create-error-type`, `task-create-error-story-points`.
 *   Server refusals (422) are placed the same way: problem+json violations by propertyPath
 *   (title, projectId / projectName -> project, teamId -> team, typeId -> type, storyPoints),
 *   domain refusals {"error", "field"} by field (project, team, type); the message is shown.
 *   The form stays open with the typed values.
 * - `task-create-cancel` closes the form without sending anything (no image / file added).
 * - after a 201: the form closes and the backlog of the selected team is shown with the new task
 *   first: one `backlog-task` row per task (data-task-id), in backlog order, with
 *   `backlog-task-title` and `backlog-task-status` ("To do" for status todo).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }
const LEGACY: FakeTeam = { id: 3, name: 'Équipe Legacy', archived: true }

const FEATURE = { id: 50, name: 'Feature' }
const BUG = { id: 51, name: 'Bug' }
const SPIKE = { id: 52, name: 'Spike' }

const KANBAI = { id: 30, name: 'Kanbai', url: null, archived: false }
const WEBSITE = { id: 31, name: 'Website', url: null, archived: false }

type Body = Record<string, unknown>

function setup(selectedTeamId: number | null = ALPHA.id, overrides: Partial<FakeTaskCreationBackend> = {}) {
  installAccountBackend({ selectedTeamId, teams: [ALPHA, BETA, LEGACY] })
  installProjectBackend({ projects: [KANBAI, WEBSITE] })
  return installTaskCreationBackend({
    teams: [ALPHA, BETA, LEGACY],
    types: [FEATURE, BUG, SPIKE],
    associations: { [ALPHA.id]: [FEATURE.id, BUG.id], [BETA.id]: [SPIKE.id], [LEGACY.id]: [FEATURE.id] },
    projects: [KANBAI, WEBSITE].map((p) => ({ id: p.id, name: p.name, archived: p.archived })),
    backlogs: {
      [ALPHA.id]: [
        backlogTask(100, ALPHA, { title: 'Existing top task', backlogPosition: 0 }),
        backlogTask(101, ALPHA, { title: 'Existing second task', backlogPosition: 4 }),
      ],
      [BETA.id]: [backlogTask(200, BETA, { title: 'Beta task', backlogPosition: 0 })],
    },
    ...overrides,
  })
}

const mounted: VueWrapper[] = []

async function openBacklog(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/backlog')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

async function settle(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 350))
  await flushPromises()
  await nextTick()
}

async function openForm(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="view-backlog"] [data-testid="task-create-open"]').trigger('click')
  await flushPromises()
  expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
}

function field(wrapper: VueWrapper, testId: string) {
  return wrapper.get(`[data-testid="task-create-form"] [data-testid="${testId}"]`)
}

async function typeProject(wrapper: VueWrapper, text: string): Promise<void> {
  const input = field(wrapper, 'task-create-project').get('[data-testid="project-autocomplete-input"]')
  await input.trigger('focus')
  await input.setValue(text)
  await settle()
}

async function pickProject(wrapper: VueWrapper, name: string): Promise<void> {
  await typeProject(wrapper, name.slice(0, 3))
  const item = field(wrapper, 'task-create-project')
    .findAll('[data-testid="project-suggestion"]')
    .find((s) => s.text().trim() === name)
  expect(item, `suggestion ${name}`).toBeDefined()
  await item!.trigger('mousedown')
  await item!.trigger('click')
  await flushPromises()
}

function typeOptions(wrapper: VueWrapper): Array<{ value: string; text: string }> {
  return field(wrapper, 'task-create-type')
    .findAll('option')
    .map((option) => ({ value: (option.element as HTMLOptionElement).value, text: option.text().trim() }))
    .filter((option) => option.value !== '')
}

async function chooseTeam(wrapper: VueWrapper, teamId: number): Promise<void> {
  await field(wrapper, 'task-create-team').setValue(String(teamId))
  await flushPromises()
  await nextTick()
}

async function chooseType(wrapper: VueWrapper, typeId: number): Promise<void> {
  await field(wrapper, 'task-create-type').setValue(String(typeId))
  await flushPromises()
}

/** Fills the required fields: title, an existing project (Kanbai), the preselected team, Feature. */
async function fillRequired(wrapper: VueWrapper, title = 'Fix login'): Promise<void> {
  await field(wrapper, 'task-create-title').setValue(title)
  await pickProject(wrapper, 'Kanbai')
  await chooseType(wrapper, FEATURE.id)
}

async function submit(wrapper: VueWrapper): Promise<void> {
  const form = wrapper.get('[data-testid="task-create-form"]')
  const button = field(wrapper, 'task-create-submit')
  if (form.element.tagName === 'FORM' && (button.element as HTMLButtonElement).type === 'submit') {
    await form.trigger('submit')
  } else {
    await button.trigger('click')
  }
  await flushPromises()
  await nextTick()
}

function posts(calls: { method: string; url: string; body: unknown }[]): Body[] {
  return calls.filter((call) => call.method === 'POST' && call.url.split('?')[0] === '/api/tasks').map((call) => call.body as Body)
}

function errorText(wrapper: VueWrapper, name: string): string {
  const error = wrapper.find(`[data-testid="task-create-error-${name}"]`)
  return error.exists() ? error.text().trim() : ''
}

function backlogRows(wrapper: VueWrapper) {
  return wrapper.findAll('[data-testid="view-backlog"] [data-testid="backlog-task"]')
}

function projectSent(body: Body): { id: unknown; name: unknown } {
  return { id: body.projectId ?? null, name: body.projectName ?? null }
}

async function typeInEditor(wrapper: VueWrapper, testId: string, text: string): Promise<void> {
  const editor = field(wrapper, testId).findComponent(RichTextEditor)
  expect(editor.exists()).toBe(true)
  const tiptap = (editor.vm as unknown as { editor: { commands: { insertContent: (c: unknown) => boolean } } }).editor
  tiptap.commands.insertContent(text)
  await flushPromises()
  await nextTick()
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TASK 085: opening the creation form', () => {
  it('offers a « Nouvelle tâche » button that opens the form without sending anything', async () => {
    const { calls } = setup()
    const wrapper = await openBacklog()

    const button = wrapper.get('[data-testid="view-backlog"] [data-testid="task-create-open"]')
    expect(button.text()).toContain('Nouvelle tâche')
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)

    await openForm(wrapper)

    for (const testId of [
      'task-create-title',
      'task-create-project',
      'task-create-team',
      'task-create-type',
      'task-create-description',
      'task-create-dod',
      'task-create-story-points',
      'task-create-submit',
      'task-create-cancel',
    ]) {
      expect(wrapper.find(`[data-testid="task-create-form"] [data-testid="${testId}"]`).exists(), testId).toBe(true)
    }
    expect(posts(calls)).toEqual([])
  })

  it('has no assignee field', async () => {
    setup()
    const wrapper = await openBacklog()
    await openForm(wrapper)

    const form = wrapper.get('[data-testid="task-create-form"]')
    expect(form.find('[data-testid*="assignee"]').exists()).toBe(false)
    expect(form.text().toLowerCase()).not.toMatch(/assign/)
  })

  it('cancels without creating anything', async () => {
    const { calls } = setup()
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await field(wrapper, 'task-create-title').setValue('Never sent')

    await field(wrapper, 'task-create-cancel').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)
    expect(posts(calls)).toEqual([])
  })
})

describe('TASK 085: team and type', () => {
  it('preselects the team selected in the header and lists only the active teams', async () => {
    setup(BETA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)

    const select = field(wrapper, 'task-create-team')
    expect((select.element as HTMLSelectElement).value).toBe(String(BETA.id))
    const offered = select
      .findAll('option')
      .map((option) => (option.element as HTMLOptionElement).value)
      .filter((value) => value !== '')
    expect(offered.sort()).toEqual([String(ALPHA.id), String(BETA.id)])
  })

  it('offers only the types associated with the chosen team', async () => {
    setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await flushPromises()

    expect(typeOptions(wrapper).map((option) => option.text).sort()).toEqual(['Bug', 'Feature'])
    expect(typeOptions(wrapper).map((option) => option.value).sort()).toEqual([String(FEATURE.id), String(BUG.id)].sort())
  })

  it('reloads the types when the team changes and clears a type no longer offered', async () => {
    setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await chooseType(wrapper, FEATURE.id)

    await chooseTeam(wrapper, BETA.id)

    expect(typeOptions(wrapper).map((option) => option.text)).toEqual(['Spike'])
    expect((field(wrapper, 'task-create-type').element as HTMLSelectElement).value).not.toBe(String(FEATURE.id))
  })

  it('sends the chosen team and type', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await field(wrapper, 'task-create-title').setValue('Spike the search')
    await pickProject(wrapper, 'Kanbai')
    await chooseTeam(wrapper, BETA.id)
    await chooseType(wrapper, SPIKE.id)

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    expect(posts(calls)[0]).toMatchObject({ teamId: BETA.id, typeId: SPIKE.id })
  })
})

describe('TASK 085: client-side validation of the required fields', () => {
  it('sends nothing without title, project and type, and shows an error under each field', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)

    await submit(wrapper)

    expect(posts(calls)).toEqual([])
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
    expect(errorText(wrapper, 'title')).not.toBe('')
    expect(errorText(wrapper, 'project')).not.toBe('')
    expect(errorText(wrapper, 'type')).not.toBe('')
    expect(errorText(wrapper, 'team')).toBe('')
  })

  it('refuses a blank title', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper, '   ')

    await submit(wrapper)

    expect(posts(calls)).toEqual([])
    expect(errorText(wrapper, 'title')).not.toBe('')
    expect(errorText(wrapper, 'project')).toBe('')
    expect(errorText(wrapper, 'type')).toBe('')
  })

  it('requires a team when none is selected in the header', async () => {
    const { calls } = setup(null)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    expect((field(wrapper, 'task-create-team').element as HTMLSelectElement).value).toBe('')
    await field(wrapper, 'task-create-title').setValue('Fix login')
    await pickProject(wrapper, 'Kanbai')

    await submit(wrapper)

    expect(posts(calls)).toEqual([])
    expect(errorText(wrapper, 'team')).not.toBe('')
    expect(errorText(wrapper, 'type')).not.toBe('')
  })

  it('refuses negative story points', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await field(wrapper, 'task-create-story-points').setValue('-1')

    await submit(wrapper)

    expect(posts(calls)).toEqual([])
    expect(errorText(wrapper, 'story-points')).not.toBe('')
  })
})

describe('TASK 085: project autocomplete', () => {
  it('sends an existing project picked from the suggestions', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    const sent = projectSent(posts(calls)[0])
    expect(sent.id === KANBAI.id || sent.name === KANBAI.name, JSON.stringify(sent)).toBe(true)
    expect(sent.id !== null && sent.name !== null).toBe(false)
  })

  it('sends a new project name (created by the backend) as projectName', async () => {
    const { calls, backend } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await field(wrapper, 'task-create-title').setValue('Bootstrap the app')
    await typeProject(wrapper, '  Mobile app  ')
    expect(field(wrapper, 'task-create-project').find('[data-testid="project-new-hint"]').exists()).toBe(true)
    await chooseType(wrapper, FEATURE.id)

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    expect(posts(calls)[0].projectName).toBe('Mobile app')
    expect(posts(calls)[0].projectId ?? null).toBeNull()
    expect(backend.projects.some((project) => project.name === 'Mobile app')).toBe(true)
  })
})

describe('TASK 085: optional fields', () => {
  it('accepts empty description, DoD and story points', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    const body = posts(calls)[0]
    expect(body.title).toBe('Fix login')
    expect(body.teamId).toBe(ALPHA.id)
    expect(body.typeId).toBe(FEATURE.id)
    expect(body.description ?? null).toBeNull()
    expect(body.dod ?? null).toBeNull()
    expect(body.storyPoints ?? null).toBeNull()
    expect(body).not.toHaveProperty('assignees')
  })

  it('sends the rich description, the rich DoD and decimal story points', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await typeInEditor(wrapper, 'task-create-description', 'Steps to reproduce')
    await typeInEditor(wrapper, 'task-create-dod', 'Login works')
    await field(wrapper, 'task-create-story-points').setValue('1.5')

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    const body = posts(calls)[0]
    expect(body.storyPoints).toBe(1.5)
    expect((body.description as Body).type).toBe('doc')
    expect(JSON.stringify(body.description)).toContain('Steps to reproduce')
    expect((body.dod as Body).type).toBe('doc')
    expect(JSON.stringify(body.dod)).toContain('Login works')
  })

  it('accepts zero story points', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await field(wrapper, 'task-create-story-points').setValue('0')

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    expect(posts(calls)[0].storyPoints).toBe(0)
  })
})

describe('TASK 085: server validation errors under the fields', () => {
  it('shows a type no longer associated with the team under the type field', async () => {
    const { calls, backend } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    // Dissociated by someone else after the form loaded the types.
    backend.associations[ALPHA.id] = [BUG.id]

    await submit(wrapper)

    expect(posts(calls)).toHaveLength(1)
    expect(errorText(wrapper, 'type')).toContain('is not associated with team')
    expect(errorText(wrapper, 'title')).toBe('')
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
    expect((field(wrapper, 'task-create-title').element as HTMLInputElement).value).toBe('Fix login')
  })

  it('shows a project refusal under the project field', async () => {
    const { backend } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    backend.nextResponse = {
      status: 422,
      body: { error: 'Project "Kanbai" is archived: reactivate it to put tasks in it.', field: 'project' },
    }

    await submit(wrapper)

    expect(errorText(wrapper, 'project')).toContain('is archived')
    expect(errorText(wrapper, 'type')).toBe('')
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
  })

  it('shows a request validation violation on the title under the title field', async () => {
    const { backend } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    backend.nextResponse = {
      status: 422,
      body: {
        type: 'https://symfony.com/errors/validation',
        title: 'Validation Failed',
        status: 422,
        detail: 'title: This value is too long. It should have 255 characters or less.',
        violations: [{ propertyPath: 'title', title: 'This value is too long. It should have 255 characters or less.' }],
      },
    }

    await submit(wrapper)

    expect(errorText(wrapper, 'title')).toContain('too long')
    expect(errorText(wrapper, 'project')).toBe('')
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
  })

  it('shows a team refusal under the team field', async () => {
    const { backend } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    backend.nextResponse = { status: 422, body: { error: 'Team "Équipe Alpha" is archived.', field: 'team' } }

    await submit(wrapper)

    expect(errorText(wrapper, 'team')).toContain('is archived')
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
  })
})

describe('TASK 085: the created task in the backlog', () => {
  it('closes the form and shows the new task first in the backlog, with the status To do', async () => {
    const { calls } = setup(ALPHA.id)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper, '  Fix login  ')

    await submit(wrapper)
    await flushPromises()

    expect(posts(calls)).toHaveLength(1)
    expect(posts(calls)[0].title).toBe('Fix login')
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)

    const rows = backlogRows(wrapper)
    expect(rows.map((row) => row.attributes('data-task-id'))).toEqual(['500', '100', '101'])
    expect(rows[0].get('[data-testid="backlog-task-title"]').text().trim()).toBe('Fix login')
    expect(rows[0].get('[data-testid="backlog-task-status"]').text().trim()).toBe('To do')
  })

  it('puts each new task above the previous one', async () => {
    setup(ALPHA.id)
    const wrapper = await openBacklog()

    await openForm(wrapper)
    await fillRequired(wrapper, 'First new task')
    await submit(wrapper)
    await openForm(wrapper)
    await fillRequired(wrapper, 'Second new task')
    await submit(wrapper)
    await flushPromises()

    expect(
      backlogRows(wrapper)
        .slice(0, 3)
        .map((row) => row.get('[data-testid="backlog-task-title"]').text().trim()),
    ).toEqual(['Second new task', 'First new task', 'Existing top task'])
  })
})
