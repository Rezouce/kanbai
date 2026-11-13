import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import TaskContentEditor from './TaskContentEditor.vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'

/**
 * TASK 086: TaskContentEditor.vue, editing the description and the DoD of an existing task
 * with the same RichTextEditor (the creation form of TASK 085 reuses RichTextEditor without a
 * taskId).
 *
 * - Props: task (the task JSON, type Task of api/tasks.ts: id, description, dod, ...),
 *   confirmAnonymization? (AnonymizationConfirm, passed to both editors).
 * - [data-testid="task-edit-description"] contains a RichTextEditor with modelValue =
 *   task.description, taskId = task.id, attachmentContext = 'description'.
 * - [data-testid="task-edit-dod"] contains a RichTextEditor with modelValue = task.dod,
 *   taskId = task.id, attachmentContext = 'dod'.
 * - [data-testid="task-edit-save"]: updateTask(task.id, ...) — PATCH /api/tasks/{id} with the
 *   loaded `version` and only the documents that changed (null when emptied, TASK 153) — then
 *   emits `saved` with the returned task. On failure: [data-testid="task-edit-error"] shows the message, no `saved`.
 * - [data-testid="task-edit-cancel"]: emits `cancel`, sends nothing.
 */

type Doc = { type: string; content?: Doc[]; attrs?: Record<string, unknown>; text?: string }

const paragraph = (text: string): Doc => ({ type: 'paragraph', content: [{ type: 'text', text }] })

const description: Doc = {
  type: 'doc',
  content: [
    { type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Context' }] },
    { type: 'image', attrs: { attachmentId: 12, alt: null, title: null } },
    { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph('Chrome')] }] },
  ],
}
const dod: Doc = { type: 'doc', content: [{ type: 'blockquote', content: [paragraph('Login works')] }] }

const task = (overrides: Record<string, unknown> = {}) => ({
  id: 7,
  title: 'Fix login',
  description,
  dod,
  project: { id: 3, name: 'Kanbai project' },
  team: { id: 4, name: 'Core team' },
  type: { id: 5, name: 'Feature' },
  storyPoints: 5,
  version: 3,
  status: 'todo',
  backlogPosition: 0,
  blocked: false,
  readyForWork: false,
  approvalCount: 0,
  requiredApprovals: 2,
  creator: { id: 1, name: 'Alice', avatar: null },
  assignees: [],
  createdAt: '2026-10-01T08:00:00.000+00:00',
  updatedAt: '2026-10-02T08:00:00.000+00:00',
  ...overrides,
})

const mounted: VueWrapper[] = []

async function mountEditor(props: Record<string, unknown> = {}): Promise<VueWrapper> {
  const wrapper = mount(TaskContentEditor, { props: { task: task(), ...props } as never, attachTo: document.body }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  await nextTick()
  return wrapper
}

function editorIn(wrapper: VueWrapper, testId: string) {
  const editor = wrapper.get(`[data-testid="${testId}"]`).findComponent(RichTextEditor)
  expect(editor.exists()).toBe(true)
  return editor
}

function tiptap(editor: ReturnType<typeof editorIn>) {
  return (editor.vm as unknown as { editor: { commands: { insertContent: (c: unknown) => boolean } } }).editor
}

/** fetch answering the attachment upload (201) and the PATCH (200, the saved task). */
function mockApi(patchStatus = 200, patchBody: unknown = null) {
  const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
    if (url.endsWith('/attachments')) {
      return {
        ok: true,
        status: 201,
        json: async () => ({
          id: 55,
          originalName: 'expected.png',
          mimeType: 'image/png',
          size: 4,
          context: 'dod',
          uploadedBy: { id: 1, name: 'Alice', avatar: null },
          createdAt: '2026-11-06T10:00:00+00:00',
          url: '/api/attachments/55',
        }),
      }
    }
    const sent = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>
    return {
      ok: patchStatus >= 200 && patchStatus < 300,
      status: patchStatus,
      json: async () => patchBody ?? task(sent),
    }
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function patchCall(fetchMock: ReturnType<typeof mockApi>): { url: string; init: RequestInit; body: Record<string, unknown> } {
  const call = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'PATCH')
  expect(call).toBeDefined()
  const [url, init] = call as unknown as [string, RequestInit]
  return { url, init, body: JSON.parse(String(init.body)) as Record<string, unknown> }
}

function nodesOfType(doc: unknown, type: string): Doc[] {
  if (!doc || typeof doc !== 'object') {
    return []
  }
  const node = doc as Doc
  const found: Doc[] = node.type === type ? [node] : []
  for (const child of node.content ?? []) {
    found.push(...nodesOfType(child, type))
  }
  return found
}

async function save(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="task-edit-save"]').trigger('click')
  await flushPromises()
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()?.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TaskContentEditor', () => {
  it('edits the description and the DoD with the same rich editor, uploads going to their own context', async () => {
    const wrapper = await mountEditor()

    const descriptionEditor = editorIn(wrapper, 'task-edit-description')
    expect(descriptionEditor.props('modelValue')).toEqual(description)
    expect(descriptionEditor.props('taskId')).toBe(7)
    expect(descriptionEditor.props('attachmentContext')).toBe('description')
    expect(descriptionEditor.props('editable')).not.toBe(false)

    const dodEditor = editorIn(wrapper, 'task-edit-dod')
    expect(dodEditor.props('modelValue')).toEqual(dod)
    expect(dodEditor.props('taskId')).toBe(7)
    expect(dodEditor.props('attachmentContext')).toBe('dod')
    expect(dodEditor.props('editable')).not.toBe(false)

    expect(wrapper.get('[data-testid="task-edit-description"] .ProseMirror img').attributes('src')).toBe('/api/attachments/12')
    expect(wrapper.get('[data-testid="task-edit-dod"] .ProseMirror blockquote').text()).toBe('Login works')
  })

  it('sends only the loaded version when the content is unchanged (round trip, TASK 153)', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await save(wrapper)

    const { url, body } = patchCall(fetchMock)
    expect(url).toBe('/api/tasks/7')
    expect(body).toEqual({ version: 3 })
  })

  it('saves the edited description, keeping its image reference', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    tiptap(editorIn(wrapper, 'task-edit-description')).commands.insertContent('More text')
    await nextTick()
    await save(wrapper)

    const { body } = patchCall(fetchMock)
    expect(nodesOfType(body.description, 'text').map((node) => node.text).join(' ')).toContain('More text')
    expect(nodesOfType(body.description, 'image').map((node) => node.attrs?.attachmentId)).toEqual([12])
    expect(nodesOfType(body.description, 'bulletList')).toHaveLength(1)
    expect(body).not.toHaveProperty('dod')
    expect(body.version).toBe(3)
  })

  it('saves a DoD image uploaded from the DoD editor', async () => {
    const fetchMock = mockApi()
    const confirm = vi.fn().mockReturnValue(true)
    const wrapper = await mountEditor({ confirmAnonymization: confirm })

    const input = wrapper.get('[data-testid="task-edit-dod"] [data-testid="rt-image-input"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['png'], 'expected.png', { type: 'image/png' })], configurable: true })
    await input.trigger('change')
    await flushPromises()
    await nextTick()
    await save(wrapper)

    expect(confirm).toHaveBeenCalledTimes(1)
    const upload = fetchMock.mock.calls.find(([url]) => String(url).endsWith('/attachments'))
    expect(upload?.[0]).toBe('/api/tasks/7/attachments')
    expect(((upload?.[1] as RequestInit).body as FormData).get('context')).toBe('dod')
    const { body } = patchCall(fetchMock)
    expect(nodesOfType(body.dod, 'image').map((node) => node.attrs?.attachmentId)).toEqual([55])
    expect(nodesOfType(body.dod, 'blockquote')).toHaveLength(1)
    expect(body).not.toHaveProperty('description')
    expect(body.version).toBe(3)
  })

  it('saves null for an emptied DoD', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    editorIn(wrapper, 'task-edit-dod').vm.$emit('update:modelValue', null)
    await nextTick()
    await save(wrapper)

    expect(patchCall(fetchMock).body.dod).toBeNull()
  })

  it('emits saved with the task returned by the API', async () => {
    const saved = task({ title: 'Fix login', updatedAt: '2026-11-06T10:00:00.000+00:00' })
    mockApi(200, saved)
    const wrapper = await mountEditor()

    await save(wrapper)

    const events = wrapper.emitted('saved') as unknown[][] | undefined
    expect(events).toHaveLength(1)
    expect(events?.[0][0]).toEqual(saved)
  })

  it('shows the API error and does not emit saved', async () => {
    mockApi(422, { error: 'description: node type "video" is not allowed' })
    const wrapper = await mountEditor()

    await save(wrapper)

    expect(wrapper.get('[data-testid="task-edit-error"]').text()).toContain('node type "video" is not allowed')
    expect(wrapper.emitted('saved')).toBeUndefined()
  })

  it('cancels without sending anything', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-cancel"]').trigger('click')

    expect(wrapper.emitted('cancel')).toHaveLength(1)
    expect(fetchMock.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method !== undefined && (init as RequestInit).method !== 'GET')).toEqual([])
  })
})
