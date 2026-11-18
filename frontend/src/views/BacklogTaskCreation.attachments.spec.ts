import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam, type RecordedCall } from '../testing/fakeAccountBackend'
import { installProjectBackend } from '../testing/fakeProjectBackend'
import {
  backlogTask,
  installTaskCreationBackend,
  type FakeTaskCreationBackend,
} from '../testing/fakeTaskCreationBackend'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'
import { anonymizationMessage, anonymizationRefusedMessage } from '../api/attachments'

/**
 * TASK 113: images and files from the task creation form of the backlog (/backlog).
 * Same DOM contract as TASK 085 (BacklogTaskCreation.spec.ts), plus a two-step creation (see
 * "Task creation with attachments" in docs/api.md; backend contract:
 * tests/Functional/TaskCreation/TaskCreationWithAttachmentsApiTest.php):
 *
 * - The description (`task-create-description`) and DoD (`task-create-dod`) editors of the form
 *   offer the image and file buttons (rt-image / rt-file, hidden inputs rt-image-input /
 *   rt-file-input), contexts "description" and "dod".
 * - Adding an image / file: the anonymization confirmation is asked first, once per file, with
 *   window.confirm(anonymizationMessage(file.name)) (the editor default); a refusal sends nothing at all.
 *   Then, if the form has no draft yet, it validates the required fields like a submission (an
 *   invalid form: errors under the fields, nothing sent, nothing inserted) and creates the
 *   DRAFT with POST /api/tasks {title, teamId, typeId, projectId | projectName, storyPoints?}
 *   without any file reference (a 422 is placed under the fields like a submission; nothing is
 *   uploaded). The draft is created once per form opening; every file is then uploaded with POST
 *   /api/tasks/{draftId}/attachments and inserted in the editor.
 * - Once the draft exists, the team can no longer be changed (`task-create-team` disabled: the
 *   draft is in that team).
 * - « Créer la tâche » with a draft: PATCH /api/tasks/{draftId} {title, description, dod,
 *   storyPoints} (no second POST); on success the form closes and the backlog is reloaded (the
 *   task appears once); on failure the message is shown (`task-create-error`), the form stays
 *   open with its content and the draft is kept.
 * - « Annuler » with a draft (or leaving the page while the form has one): DELETE
 *   /api/tasks/{draftId} {"confirmed": true}, which physically deletes the draft and its
 *   attachments; no PATCH. The next opening of the form starts from scratch (a new creation is
 *   a single POST when no file is added).
 * - Without any image / file, the creation stays a single POST /api/tasks (TASK 085).
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA: FakeTeam = { id: 2, name: 'Équipe Beta', archived: false }

const FEATURE = { id: 50, name: 'Feature' }
const SPIKE = { id: 52, name: 'Spike' }

const KANBAI = { id: 30, name: 'Kanbai', url: null, archived: false }

type Json = Record<string, unknown>
type Doc = { type: string; content?: Doc[]; attrs?: Record<string, unknown>; text?: string }

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

interface DraftApi {
  calls: RecordedCall[]
  /** Attachments by task id. */
  attachments: Record<number, Json[]>
  /** Forced answer of the next PATCH /api/tasks/{id}. */
  patchFailure: { status: number; error: string } | null
}

/**
 * Fake of the task endpoints the two-step creation uses, on top of the creation backend (the
 * tasks live in its backlogs): POST /api/tasks/{id}/attachments -> 201 the attachment JSON;
 * PATCH /api/tasks/{id} -> 200 the task JSON, changes applied; DELETE /api/tasks/{id} -> 204, the
 * task and its attachments removed; GET /api/tasks/{id} -> 200 the task JSON + attachments.
 */
function installDraftApi(backend: FakeTaskCreationBackend): DraftApi {
  const api: DraftApi = { calls: [], attachments: {}, patchFailure: null }
  const previous = globalThis.fetch as typeof fetch
  let nextAttachmentId = 700

  function find(id: number): { list: Json[]; task: Json } | null {
    for (const list of Object.values(backend.backlogs)) {
      const task = list.find((candidate) => candidate.id === id)
      if (task) {
        return { list, task }
      }
    }
    return null
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      const upload = /^\/api\/tasks\/(\d+)\/attachments$/.exec(path)
      const single = /^\/api\/tasks\/(\d+)$/.exec(path)
      const handled = (upload !== null && method === 'POST') || (single !== null && ['GET', 'PATCH', 'DELETE'].includes(method))
      if (!handled) {
        return previous(input, init)
      }
      const body = typeof init?.body === 'string' && init.body !== '' ? JSON.parse(init.body) : init?.body
      api.calls.push({ method, url: path, body })

      const id = Number((upload ?? single)![1])
      const found = find(id)
      if (found === null) {
        return jsonResponse(404, { error: 'Task not found.' })
      }

      if (upload !== null) {
        const form = body as FormData
        const file = form.get('file') as File
        if (form.get('anonymized') !== '1') {
          return jsonResponse(422, { error: 'The anonymization of the file must be confirmed.' })
        }
        const attachmentId = nextAttachmentId++
        const attachment = {
          id: attachmentId,
          originalName: file.name,
          mimeType: file.type,
          size: file.size,
          context: String(form.get('context') ?? 'task'),
          uploadedBy: { id: 1, name: 'Bob', avatar: null },
          createdAt: '2026-11-10T10:00:00.000+00:00',
          url: `/api/attachments/${attachmentId}`,
        }
        ;(api.attachments[id] ??= []).push(attachment)
        return jsonResponse(201, attachment)
      }

      const { inActiveSprint: _ignored, ...taskJson } = found.task
      if (method === 'GET') {
        return jsonResponse(200, { ...taskJson, attachments: api.attachments[id] ?? [] })
      }
      if (method === 'DELETE') {
        found.list.splice(found.list.indexOf(found.task), 1)
        delete api.attachments[id]
        return jsonResponse(204)
      }
      if (api.patchFailure !== null) {
        const failure = api.patchFailure
        api.patchFailure = null
        return jsonResponse(failure.status, { error: failure.error })
      }
      const patch = (body ?? {}) as Json
      for (const key of ['title', 'description', 'dod', 'storyPoints']) {
        if (key in patch) {
          found.task[key] = key === 'title' ? String(patch.title).trim() : JSON.parse(JSON.stringify(patch[key]))
        }
      }
      const { inActiveSprint: _again, ...updated } = found.task
      return jsonResponse(200, updated)
    }),
  )

  return api
}

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  installProjectBackend({ projects: [KANBAI] })
  const creation = installTaskCreationBackend({
    teams: [ALPHA, BETA],
    types: [FEATURE, SPIKE],
    associations: { [ALPHA.id]: [FEATURE.id], [BETA.id]: [SPIKE.id] },
    projects: [{ id: KANBAI.id, name: KANBAI.name, archived: false }],
    backlogs: { [ALPHA.id]: [backlogTask(100, ALPHA, { title: 'Existing task', backlogPosition: 0 })], [BETA.id]: [] },
  })
  const draftApi = installDraftApi(creation.backend)
  return { ...creation, draftApi }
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

async function pickProject(wrapper: VueWrapper, name: string): Promise<void> {
  const input = field(wrapper, 'task-create-project').get('[data-testid="project-autocomplete-input"]')
  await input.trigger('focus')
  await input.setValue(name.slice(0, 3))
  await settle()
  const item = field(wrapper, 'task-create-project')
    .findAll('[data-testid="project-suggestion"]')
    .find((s) => s.text().trim() === name)
  expect(item, `suggestion ${name}`).toBeDefined()
  await item!.trigger('mousedown')
  await item!.trigger('click')
  await flushPromises()
}

async function fillRequired(wrapper: VueWrapper, title = 'Fix login'): Promise<void> {
  await field(wrapper, 'task-create-title').setValue(title)
  await pickProject(wrapper, 'Kanbai')
  await field(wrapper, 'task-create-type').setValue(String(FEATURE.id))
  await flushPromises()
}

/** Chooses a file in the image / file input of the description or DoD editor of the form. */
async function addFile(wrapper: VueWrapper, editorTestId: 'task-create-description' | 'task-create-dod', kind: 'image' | 'file', file: File): Promise<void> {
  const container = field(wrapper, editorTestId)
  expect(container.find(`[data-testid="rt-${kind}"]`).exists(), `rt-${kind} in ${editorTestId}`).toBe(true)
  const input = container.get(`[data-testid="rt-${kind}-input"]`)
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  await input.trigger('change')
  for (let i = 0; i < 4; i++) {
    await flushPromises()
    await nextTick()
  }
}

async function submit(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="task-create-form"]').trigger('submit')
  await flushPromises()
  await nextTick()
  await flushPromises()
}

async function cancel(wrapper: VueWrapper): Promise<void> {
  await field(wrapper, 'task-create-cancel').trigger('click')
  await flushPromises()
  await nextTick()
  await flushPromises()
}

function editorJson(wrapper: VueWrapper, editorTestId: string): Doc {
  const editor = field(wrapper, editorTestId).findComponent(RichTextEditor)
  return (editor.vm as unknown as { editor: { getJSON: () => Doc } }).editor.getJSON()
}

async function typeInEditor(wrapper: VueWrapper, editorTestId: string, text: string): Promise<void> {
  const editor = field(wrapper, editorTestId).findComponent(RichTextEditor)
  ;(editor.vm as unknown as { editor: { commands: { insertContent: (c: unknown) => boolean } } }).editor.commands.insertContent(text)
  await flushPromises()
  await nextTick()
}

function nodesOfType(doc: Doc | null | undefined, type: string): Doc[] {
  if (!doc) {
    return []
  }
  const found: Doc[] = doc.type === type ? [doc] : []
  for (const child of doc.content ?? []) {
    found.push(...nodesOfType(child, type))
  }
  return found
}

function taskPosts(calls: RecordedCall[]): Json[] {
  return calls.filter((call) => call.method === 'POST' && call.url.split('?')[0] === '/api/tasks').map((call) => call.body as Json)
}

function uploads(api: DraftApi): RecordedCall[] {
  return api.calls.filter((call) => call.method === 'POST' && call.url.endsWith('/attachments'))
}

function callsOf(api: DraftApi, method: string): RecordedCall[] {
  return api.calls.filter((call) => call.method === method)
}

function backlogTitles(wrapper: VueWrapper): string[] {
  return wrapper
    .findAll('[data-testid="view-backlog"] [data-testid="backlog-task"] [data-testid="backlog-task-title"]')
    .map((title) => title.text().trim())
}

const png = (name = 'screen.png') => new File([new Uint8Array([0x89, 0x50, 0x4e, 0x47])], name, { type: 'image/png' })
const pdf = (name = 'spec.pdf') => new File(['%PDF-1.4'], name, { type: 'application/pdf' })

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()!.unmount()
  }
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('TASK 113: image and file buttons in the creation form', () => {
  it('offers the image and file buttons in the description and DoD editors', async () => {
    const { calls, draftApi } = setup()
    const wrapper = await openBacklog()
    await openForm(wrapper)

    for (const editor of ['task-create-description', 'task-create-dod']) {
      for (const testId of ['rt-image', 'rt-file', 'rt-image-input', 'rt-file-input']) {
        expect(field(wrapper, editor).find(`[data-testid="${testId}"]`).exists(), `${editor} ${testId}`).toBe(true)
      }
    }
    // Displaying the buttons creates nothing.
    expect(taskPosts(calls)).toEqual([])
    expect(draftApi.calls).toEqual([])
  })
})

describe('TASK 113: adding an image or a file creates the draft, then uploads to it', () => {
  it('inserts an image in the description after the anonymization confirmation', async () => {
    const { calls, draftApi } = setup()
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await typeInEditor(wrapper, 'task-create-description', 'The error:')

    await addFile(wrapper, 'task-create-description', 'image', png())

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('screen.png'))
    // The draft: the required fields, no file reference.
    const drafts = taskPosts(calls)
    expect(drafts).toHaveLength(1)
    expect(drafts[0]).toMatchObject({ title: 'Fix login', teamId: ALPHA.id, typeId: FEATURE.id })
    expect(drafts[0].projectId ?? drafts[0].projectName).toBeTruthy()
    expect(nodesOfType(drafts[0].description as Doc | null, 'image')).toHaveLength(0)
    expect(nodesOfType(drafts[0].dod as Doc | null, 'image')).toHaveLength(0)
    const draftId = 500
    // The upload, to the draft, in the description context.
    expect(uploads(draftApi).map((call) => call.url)).toEqual([`/api/tasks/${draftId}/attachments`])
    const form = uploads(draftApi)[0].body as FormData
    expect(form.get('anonymized')).toBe('1')
    expect(form.get('context')).toBe('description')
    expect((form.get('file') as File).name).toBe('screen.png')
    // The image is in the description editor.
    const description = editorJson(wrapper, 'task-create-description')
    expect(nodesOfType(description, 'image').map((node) => node.attrs?.attachmentId)).toEqual([700])
    expect(JSON.stringify(description)).toContain('The error:')
    expect(field(wrapper, 'task-create-description').get('.ProseMirror img').attributes('src')).toBe('/api/attachments/700')
    // The form stays open, nothing else was sent.
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
    expect(callsOf(draftApi, 'PATCH')).toEqual([])
    expect(callsOf(draftApi, 'DELETE')).toEqual([])
  })

  it('inserts a file in the DoD, uploaded in the dod context', async () => {
    const { calls, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)

    await addFile(wrapper, 'task-create-dod', 'file', pdf())

    expect(taskPosts(calls)).toHaveLength(1)
    expect(uploads(draftApi)).toHaveLength(1)
    expect((uploads(draftApi)[0].body as FormData).get('context')).toBe('dod')
    const files = nodesOfType(editorJson(wrapper, 'task-create-dod'), 'attachment')
    expect(files.map((node) => node.attrs)).toEqual([expect.objectContaining({ attachmentId: 700, name: 'spec.pdf' })])
    expect(nodesOfType(editorJson(wrapper, 'task-create-description'), 'attachment')).toHaveLength(0)
  })

  it('asks one confirmation per added file and creates the draft only once', async () => {
    const { calls, draftApi } = setup()
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)

    await addFile(wrapper, 'task-create-description', 'image', png())
    await addFile(wrapper, 'task-create-description', 'file', pdf())
    await addFile(wrapper, 'task-create-dod', 'image', png('expected.png'))

    expect(confirm).toHaveBeenCalledTimes(3)
    // TASK 198: each confirmation names its file.
    expect(confirm.mock.calls.map((args) => args[0])).toEqual([
      anonymizationMessage('screen.png'),
      anonymizationMessage('spec.pdf'),
      anonymizationMessage('expected.png'),
    ])
    expect(taskPosts(calls)).toHaveLength(1)
    expect(uploads(draftApi).map((call) => call.url)).toEqual([
      '/api/tasks/500/attachments',
      '/api/tasks/500/attachments',
      '/api/tasks/500/attachments',
    ])
    expect(uploads(draftApi).map((call) => (call.body as FormData).get('context'))).toEqual(['description', 'description', 'dod'])
  })

  it('sends nothing at all when the anonymization is refused', async () => {
    const { calls, draftApi } = setup()
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)

    await addFile(wrapper, 'task-create-description', 'image', png())

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(taskPosts(calls)).toEqual([])
    expect(draftApi.calls).toEqual([])
    expect(nodesOfType(editorJson(wrapper, 'task-create-description'), 'image')).toHaveLength(0)
    // TASK 198: the refused file is signalled by name.
    expect(wrapper.get('[data-testid="task-create-description"] [data-testid="rt-upload-error"]').text()).toBe(
      anonymizationRefusedMessage('screen.png'),
    )
  })

  it('creates no draft and uploads nothing while required fields are missing', async () => {
    const { calls, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)

    await addFile(wrapper, 'task-create-description', 'image', png())

    expect(taskPosts(calls)).toEqual([])
    expect(draftApi.calls).toEqual([])
    expect(wrapper.find('[data-testid="task-create-error-title"]').text().trim()).not.toBe('')
    expect(nodesOfType(editorJson(wrapper, 'task-create-description'), 'image')).toHaveLength(0)
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
  })

  it('shows a refusal of the draft under its field and uploads nothing', async () => {
    const { calls, backend, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    backend.nextResponse = { status: 422, body: { error: 'Project "Kanbai" is archived: reactivate it to put tasks in it.', field: 'project' } }

    await addFile(wrapper, 'task-create-description', 'image', png())

    expect(taskPosts(calls)).toHaveLength(1)
    expect(uploads(draftApi)).toEqual([])
    expect(wrapper.find('[data-testid="task-create-error-project"]').text()).toContain('archived')
    expect(nodesOfType(editorJson(wrapper, 'task-create-description'), 'image')).toHaveLength(0)
  })

  it('locks the team once the draft exists', async () => {
    setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    expect((field(wrapper, 'task-create-team').element as HTMLSelectElement).disabled).toBe(false)

    await addFile(wrapper, 'task-create-description', 'image', png())

    expect((field(wrapper, 'task-create-team').element as HTMLSelectElement).disabled).toBe(true)
  })
})

describe('TASK 113: creating the task after adding files', () => {
  it('saves the final content on the draft and shows the task once in the backlog', async () => {
    const { calls, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper, 'Draft title')
    await typeInEditor(wrapper, 'task-create-description', 'Steps:')
    await addFile(wrapper, 'task-create-description', 'image', png())
    await addFile(wrapper, 'task-create-dod', 'file', pdf())
    await field(wrapper, 'task-create-title').setValue('  Fix login  ')
    await field(wrapper, 'task-create-story-points').setValue('1.5')

    await submit(wrapper)

    expect(taskPosts(calls)).toHaveLength(1)
    const patches = callsOf(draftApi, 'PATCH')
    expect(patches.map((call) => call.url)).toEqual(['/api/tasks/500'])
    const body = patches[0].body as Json
    expect(body.title).toBe('Fix login')
    expect(body.storyPoints).toBe(1.5)
    expect(JSON.stringify(body.description)).toContain('Steps:')
    expect(nodesOfType(body.description as Doc, 'image').map((node) => node.attrs?.attachmentId)).toEqual([700])
    expect(nodesOfType(body.dod as Doc, 'attachment').map((node) => node.attrs)).toEqual([
      expect.objectContaining({ attachmentId: 701, name: 'spec.pdf' }),
    ])
    expect(callsOf(draftApi, 'DELETE')).toEqual([])
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)
    expect(backlogTitles(wrapper)).toEqual(['Fix login', 'Existing task'])
  })

  it('reads the rich content back identically after the creation', async () => {
    const { draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await typeInEditor(wrapper, 'task-create-description', 'Steps:')
    await addFile(wrapper, 'task-create-description', 'image', png())
    await typeInEditor(wrapper, 'task-create-dod', 'Login works')
    await addFile(wrapper, 'task-create-dod', 'image', png('expected.png'))
    const typedDescription = JSON.parse(JSON.stringify(editorJson(wrapper, 'task-create-description'))) as Doc
    const typedDod = JSON.parse(JSON.stringify(editorJson(wrapper, 'task-create-dod'))) as Doc

    await submit(wrapper)

    // What the API returns for the created task is what was in the editors.
    const response = await fetch('/api/tasks/500')
    const stored = (await response.json()) as { description: Doc; dod: Doc; attachments: Json[] }
    expect(stored.description).toEqual(typedDescription)
    expect(stored.dod).toEqual(typedDod)
    expect(stored.attachments.map((attachment) => [attachment.id, attachment.context])).toEqual([
      [700, 'description'],
      [701, 'dod'],
    ])
    expect(callsOf(draftApi, 'PATCH')).toHaveLength(1)

    // Loaded again in an editor (task detail), the documents are unchanged and the images shown.
    for (const [doc, src] of [
      [stored.description, '/api/attachments/700'],
      [stored.dod, '/api/attachments/701'],
    ] as const) {
      const reloaded = mount(RichTextEditor, { props: { modelValue: doc, editable: false }, attachTo: document.body })
      mounted.push(reloaded as unknown as VueWrapper)
      await flushPromises()
      await nextTick()
      expect((reloaded.vm as unknown as { editor: { getJSON: () => Doc } }).editor.getJSON()).toEqual(doc)
      expect(reloaded.get('.ProseMirror img').attributes('src')).toBe(src)
      expect(reloaded.emitted('update:modelValue')).toBeUndefined()
    }
  })

  it('keeps the form, its content and the draft when saving the draft fails', async () => {
    const { draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await addFile(wrapper, 'task-create-description', 'image', png())
    draftApi.patchFailure = { status: 422, error: 'Invalid description.' }

    await submit(wrapper)

    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-create-error"]').text()).toContain('Invalid description.')
    expect(nodesOfType(editorJson(wrapper, 'task-create-description'), 'image')).toHaveLength(1)
    expect(callsOf(draftApi, 'DELETE')).toEqual([])

    // A second attempt saves the same draft.
    await submit(wrapper)
    expect(callsOf(draftApi, 'PATCH').map((call) => call.url)).toEqual(['/api/tasks/500', '/api/tasks/500'])
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)
  })
})

describe('TASK 113: a cancelled creation leaves nothing', () => {
  it('deletes the draft and its attachments on « Annuler »', async () => {
    const { backend, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await addFile(wrapper, 'task-create-description', 'image', png())
    await addFile(wrapper, 'task-create-dod', 'file', pdf())

    await cancel(wrapper)

    const deletions = callsOf(draftApi, 'DELETE')
    expect(deletions.map((call) => call.url)).toEqual(['/api/tasks/500'])
    expect(deletions[0].body).toMatchObject({ confirmed: true })
    expect(callsOf(draftApi, 'PATCH')).toEqual([])
    expect(wrapper.find('[data-testid="task-create-form"]').exists()).toBe(false)
    // Nothing is left in the (fake) backend: no task, no attachment.
    expect(backend.backlogs[ALPHA.id].map((task) => task.id)).toEqual([100])
    expect(draftApi.attachments[500]).toBeUndefined()
    await flushPromises()
    expect(backlogTitles(wrapper)).not.toContain('Fix login')
  })

  it('sends nothing on « Annuler » when no file was added', async () => {
    const { calls, draftApi } = setup()
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)

    await cancel(wrapper)

    expect(taskPosts(calls)).toEqual([])
    expect(draftApi.calls).toEqual([])
  })

  it('deletes the draft when the page is left with the form open', async () => {
    const { backend, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await addFile(wrapper, 'task-create-description', 'image', png())

    mounted.splice(mounted.indexOf(wrapper), 1)
    wrapper.unmount()
    await flushPromises()

    expect(callsOf(draftApi, 'DELETE').map((call) => call.url)).toEqual(['/api/tasks/500'])
    expect(backend.backlogs[ALPHA.id].map((task) => task.id)).toEqual([100])
  })

  it('starts a new creation from scratch after a cancelled one', async () => {
    const { calls, draftApi } = setup()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openBacklog()
    await openForm(wrapper)
    await fillRequired(wrapper)
    await addFile(wrapper, 'task-create-description', 'image', png())
    await cancel(wrapper)

    await openForm(wrapper)
    expect(nodesOfType(editorJson(wrapper, 'task-create-description'), 'image')).toHaveLength(0)
    expect((field(wrapper, 'task-create-team').element as HTMLSelectElement).disabled).toBe(false)
    await fillRequired(wrapper, 'Second task')
    await submit(wrapper)

    // A single POST with the whole content, no PATCH of the deleted draft.
    const posts = taskPosts(calls)
    expect(posts).toHaveLength(2)
    expect(posts[1]).toMatchObject({ title: 'Second task', teamId: ALPHA.id, typeId: FEATURE.id })
    expect(callsOf(draftApi, 'PATCH')).toEqual([])
    expect(backlogTitles(wrapper)).toEqual(['Second task', 'Existing task'])
  })
})
