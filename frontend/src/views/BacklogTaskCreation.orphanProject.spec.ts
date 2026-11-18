import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { installProjectBackend } from '../testing/fakeProjectBackend'
import { backlogTask, installTaskCreationBackend, type FakeTaskCreationBackend } from '../testing/fakeTaskCreationBackend'

/**
 * TASK 197: a cancelled task creation does not leave the project its draft created.
 *
 * In « Nouvelle tâche » (/backlog), adding an image creates the draft with POST /api/tasks (TASK
 * 113); with a new project name typed in the autocomplete, that POST creates the project and
 * answers `projectCreated: true`. « Annuler » deletes the draft (DELETE /api/tasks/{draftId}
 * {"confirmed": true}) and THEN, only when the draft answer said `projectCreated: true`, deletes
 * that project with DELETE /api/projects/{project.id}. The backend refuses (409) a project still
 * referenced by a task or frozen by a closed sprint: that refusal is silent (the project is
 * kept, the form closes, no error is shown). A draft in an existing project (picked, or reused by
 * its name) never deletes the project.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const FEATURE = { id: 50, name: 'Feature' }
const KANBAI = { id: 30, name: 'Kanbai', url: null, archived: false }

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

/**
 * On top of the creation backend: POST /api/tasks/{id}/attachments -> 201; DELETE /api/tasks/{id}
 * -> 204, the task removed from the backlogs. Records every mutating request (method + path) in
 * order, whoever answers it.
 */
function installDraftApi(backend: FakeTaskCreationBackend): { sequence: string[] } {
  const sequence: string[] = []
  const previous = globalThis.fetch as typeof fetch
  let nextAttachmentId = 700

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      if (method !== 'GET') {
        sequence.push(`${method} ${path}`)
      }
      const upload = /^\/api\/tasks\/(\d+)\/attachments$/.exec(path)
      if (upload !== null && method === 'POST') {
        const form = init?.body as FormData
        const id = nextAttachmentId++
        return jsonResponse(201, {
          id,
          originalName: (form.get('file') as File).name,
          mimeType: 'image/png',
          size: 4,
          context: String(form.get('context') ?? 'task'),
          uploadedBy: { id: 1, name: 'Bob', avatar: null },
          createdAt: '2026-11-18T10:00:00.000+00:00',
          url: `/api/attachments/${id}`,
        })
      }
      const single = /^\/api\/tasks\/(\d+)$/.exec(path)
      if (single !== null && method === 'DELETE') {
        const id = Number(single[1])
        for (const list of Object.values(backend.backlogs)) {
          const index = list.findIndex((task) => task.id === id)
          if (index >= 0) {
            list.splice(index, 1)
            return jsonResponse(204)
          }
        }
        return jsonResponse(404, { error: 'Task not found.' })
      }
      return previous(input, init)
    }),
  )

  return { sequence }
}

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  installProjectBackend({ projects: [KANBAI] })
  const creation = installTaskCreationBackend({
    teams: [ALPHA],
    types: [FEATURE],
    associations: { [ALPHA.id]: [FEATURE.id] },
    projects: [{ id: KANBAI.id, name: KANBAI.name, archived: false }],
    backlogs: { [ALPHA.id]: [backlogTask(100, ALPHA, { title: 'Existing task', backlogPosition: 0 })] },
  })
  const draftApi = installDraftApi(creation.backend)
  return { ...creation, ...draftApi }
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

function field(wrapper: VueWrapper, testId: string) {
  return wrapper.get(`[data-testid="task-create-form"] [data-testid="${testId}"]`)
}

async function openForm(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="view-backlog"] [data-testid="task-create-open"]').trigger('click')
  await flushPromises()
  expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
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

async function fillWithProject(wrapper: VueWrapper, project: { pick: string } | { type: string }): Promise<void> {
  await field(wrapper, 'task-create-title').setValue('Bootstrap the app')
  if ('pick' in project) {
    await pickProject(wrapper, project.pick)
  } else {
    await typeProject(wrapper, project.type)
  }
  await field(wrapper, 'task-create-type').setValue(String(FEATURE.id))
  await flushPromises()
}

async function addImage(wrapper: VueWrapper): Promise<void> {
  const input = field(wrapper, 'task-create-description').get('[data-testid="rt-image-input"]')
  Object.defineProperty(input.element, 'files', {
    value: [new File([new Uint8Array([0x89, 0x50, 0x4e, 0x47])], 'screen.png', { type: 'image/png' })],
    configurable: true,
  })
  await input.trigger('change')
  for (let i = 0; i < 4; i++) {
    await flushPromises()
    await nextTick()
  }
}

async function cancel(wrapper: VueWrapper): Promise<void> {
  await field(wrapper, 'task-create-cancel').trigger('click')
  for (let i = 0; i < 4; i++) {
    await flushPromises()
    await nextTick()
  }
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('TASK 197: cancelling a new task does not leave the project its draft created', () => {
  it('deletes the project created by the draft, after the draft', async () => {
    const { backend, sequence } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillWithProject(wrapper, { type: 'Mobile app' })
    await addImage(wrapper)
    const created = backend.projects.find((project) => project.name === 'Mobile app')
    expect(created, 'the draft created the project').toBeDefined()

    await cancel(wrapper)

    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)
    expect(backend.projects.some((project) => project.name === 'Mobile app')).toBe(false)
    expect(backend.projects.some((project) => project.id === KANBAI.id)).toBe(true)
    const draftDeletion = sequence.indexOf('DELETE /api/tasks/500')
    const projectDeletion = sequence.indexOf(`DELETE /api/projects/${created!.id}`)
    expect(draftDeletion).toBeGreaterThanOrEqual(0)
    expect(projectDeletion).toBeGreaterThan(draftDeletion)
  })

  it('keeps a picked existing project', async () => {
    const { backend, sequence } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillWithProject(wrapper, { pick: 'Kanbai' })
    await addImage(wrapper)

    await cancel(wrapper)

    expect(sequence).toContain('DELETE /api/tasks/500')
    expect(sequence.filter((call) => call.startsWith('DELETE /api/projects/'))).toEqual([])
    expect(backend.projects.some((project) => project.id === KANBAI.id)).toBe(true)
  })

  it('keeps an existing project reused through its typed name', async () => {
    const { backend, sequence } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillWithProject(wrapper, { type: 'KANBAI' })
    await addImage(wrapper)

    await cancel(wrapper)

    expect(sequence).toContain('DELETE /api/tasks/500')
    expect(sequence.filter((call) => call.startsWith('DELETE /api/projects/'))).toEqual([])
    expect(backend.projects.some((project) => project.id === KANBAI.id)).toBe(true)
  })

  it('silently keeps the created project when another task uses it meanwhile', async () => {
    const { backend } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillWithProject(wrapper, { type: 'Mobile app' })
    await addImage(wrapper)
    const created = backend.projects.find((project) => project.name === 'Mobile app')!
    // Someone else created a task in that project in the meantime.
    backend.backlogs[ALPHA.id].push(backlogTask(101, ALPHA, { project: { id: created.id, name: created.name }, backlogPosition: 1 }))

    await cancel(wrapper)

    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)
    expect(backend.projects.some((project) => project.id === created.id)).toBe(true)
    expect(wrapper.text()).not.toContain('archive it instead')
  })
})
