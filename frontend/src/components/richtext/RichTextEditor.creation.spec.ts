import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import RichTextEditor from './RichTextEditor.vue'
import { anonymizationMessage } from '@/api/attachments'

/**
 * TASK 113: RichTextEditor.vue in the task creation form, where the task does not exist yet.
 *
 * Contract added to the TASK 086 one (RichTextEditor.attachments.spec.ts):
 * - New prop `resolveTaskId?: () => Promise<number | null>`: called when an image / file is
 *   added while `taskId` is null (creation form). It creates the draft task (two-step creation,
 *   see docs/api.md) and resolves with its id, or with null when the task cannot be created yet
 *   (the form shows why, e.g. a missing title): then nothing is uploaded nor inserted and the
 *   editor shows no error of its own. A rejection is shown like an upload failure
 *   ([data-testid="rt-upload-error"], role alert, with the error message).
 * - In editable mode, the image and file buttons (rt-image, rt-file and their hidden inputs) are
 *   rendered when `taskId` is set OR `resolveTaskId` is given; without both, none (as before).
 * - Order for every image / file added: the anonymization confirmation FIRST, asked exactly once
 *   (a refusal sends nothing and does not call resolveTaskId: no draft is created for nothing),
 *   then resolveTaskId (only when taskId is null), then POST /api/tasks/{id}/attachments
 *   (multipart, anonymized = 1, context = attachmentContext) without asking again, then the
 *   insertion of the node and `attachment-added`, as with a taskId.
 * - When `taskId` is set, resolveTaskId is never called.
 */

type Doc = { type: string; content?: Doc[]; attrs?: Record<string, unknown>; text?: string }

const mounted: VueWrapper[] = []

async function mountEditor(props: Record<string, unknown>): Promise<VueWrapper> {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const wrapper = mount(RichTextEditor, { props: props as any, attachTo: document.body }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  await nextTick()
  return wrapper
}

function lastEmitted(wrapper: VueWrapper): Doc | null | undefined {
  const events = wrapper.emitted('update:modelValue') as unknown[][] | undefined
  if (!events || events.length === 0) {
    return undefined
  }
  return events[events.length - 1][0] as Doc | null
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

const paragraph = (text: string): Doc => ({ type: 'paragraph', content: [{ type: 'text', text }] })

const attachmentJson = (overrides: Record<string, unknown> = {}) => ({
  id: 42,
  originalName: 'screen.png',
  mimeType: 'image/png',
  size: 68,
  context: 'description',
  uploadedBy: { id: 1, name: 'Bob', avatar: null },
  createdAt: '2026-11-10T10:00:00+00:00',
  url: '/api/attachments/42',
  ...overrides,
})

function mockFetch(status: number, body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

async function chooseFile(wrapper: VueWrapper, inputTestId: string, file: File): Promise<void> {
  const input = wrapper.get(`[data-testid="${inputTestId}"]`)
  expect((input.element as HTMLInputElement).type).toBe('file')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  await input.trigger('change')
  await flushPromises()
  await nextTick()
  await flushPromises()
}

const png = () => new File([new Uint8Array([0x89, 0x50, 0x4e, 0x47])], 'screen.png', { type: 'image/png' })
const pdf = () => new File(['%PDF-1.4'], 'spec.pdf', { type: 'application/pdf' })

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()?.unmount()
  }
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('TASK 113: image and file buttons in the creation form', () => {
  it('renders the image and file buttons without taskId when resolveTaskId is given', async () => {
    const wrapper = await mountEditor({ modelValue: null, resolveTaskId: vi.fn().mockResolvedValue(7) })

    expect(wrapper.find('[data-testid="rt-image"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="rt-file"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="rt-image-input"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="rt-file-input"]').exists()).toBe(true)
  })

  it('still renders no image or file button in read-only mode', async () => {
    const wrapper = await mountEditor({ modelValue: null, editable: false, resolveTaskId: vi.fn().mockResolvedValue(7) })

    expect(wrapper.find('[data-testid="rt-image"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="rt-file"]').exists()).toBe(false)
  })

  it('does not create the draft when the buttons are only displayed or clicked', async () => {
    const resolveTaskId = vi.fn().mockResolvedValue(7)
    const wrapper = await mountEditor({ modelValue: null, resolveTaskId })
    const input = wrapper.get('[data-testid="rt-image-input"]').element as HTMLInputElement
    vi.spyOn(input, 'click').mockImplementation(() => {})

    await wrapper.get('[data-testid="rt-image"]').trigger('click')
    await flushPromises()

    expect(resolveTaskId).not.toHaveBeenCalled()
  })
})

describe('TASK 113: adding an image or a file before the task exists', () => {
  it('confirms the anonymization once, resolves the task, uploads to it, then inserts the image', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const order: string[] = []
    const confirm = vi.fn(() => {
      order.push('confirm')
      return true
    })
    const resolveTaskId = vi.fn(async () => {
      order.push('resolve')
      return 77
    })
    const wrapper = await mountEditor({
      modelValue: { type: 'doc', content: [paragraph('The error:')] },
      attachmentContext: 'description',
      confirmAnonymization: confirm,
      resolveTaskId,
    })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('screen.png'))
    expect(resolveTaskId).toHaveBeenCalledTimes(1)
    expect(order).toEqual(['confirm', 'resolve'])
    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/tasks/77/attachments')
    expect(init.method).toBe('POST')
    const form = init.body as FormData
    expect(form.get('anonymized')).toBe('1')
    expect(form.get('context')).toBe('description')
    expect((form.get('file') as File).name).toBe('screen.png')

    const emitted = lastEmitted(wrapper)
    expect(nodesOfType(emitted, 'text').map((node) => node.text)).toContain('The error:')
    expect(nodesOfType(emitted, 'image').map((node) => node.attrs?.attachmentId)).toEqual([42])
    expect(wrapper.get('.ProseMirror img').attributes('src')).toBe('/api/attachments/42')
    const events = wrapper.emitted('attachment-added') as unknown[][] | undefined
    expect(events).toHaveLength(1)
    expect(events?.[0][0]).toMatchObject({ id: 42 })
  })

  it('uploads a file in the dod context and inserts an attachment node', async () => {
    const fetchMock = mockFetch(201, attachmentJson({ id: 44, originalName: 'spec.pdf', mimeType: 'application/pdf', context: 'dod', url: '/api/attachments/44' }))
    const confirm = vi.fn().mockReturnValue(true)
    const wrapper = await mountEditor({ modelValue: null, attachmentContext: 'dod', confirmAnonymization: confirm, resolveTaskId: async () => 78 })

    await chooseFile(wrapper, 'rt-file-input', pdf())

    expect(confirm).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/tasks/78/attachments')
    expect((init.body as FormData).get('context')).toBe('dod')
    expect(nodesOfType(lastEmitted(wrapper), 'attachment')[0]?.attrs).toMatchObject({ attachmentId: 44, name: 'spec.pdf' })
    expect(wrapper.get('.ProseMirror a.rt-attachment').attributes('href')).toBe('/api/attachments/44')
  })

  it('asks one confirmation per added file', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce({ ok: true, status: 201, json: async () => attachmentJson() })
      .mockResolvedValueOnce({ ok: true, status: 201, json: async () => attachmentJson({ id: 43, originalName: 'spec.pdf', url: '/api/attachments/43' }) })
    vi.stubGlobal('fetch', fetchMock)
    const confirm = vi.fn().mockReturnValue(true)
    const wrapper = await mountEditor({ modelValue: null, confirmAnonymization: confirm, resolveTaskId: async () => 77 })

    await chooseFile(wrapper, 'rt-image-input', png())
    await chooseFile(wrapper, 'rt-file-input', pdf())

    expect(confirm).toHaveBeenCalledTimes(2)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(nodesOfType(lastEmitted(wrapper), 'image')).toHaveLength(1)
    expect(nodesOfType(lastEmitted(wrapper), 'attachment')).toHaveLength(1)
  })

  it('creates nothing when the anonymization is refused', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const resolveTaskId = vi.fn().mockResolvedValue(77)
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Text')] }, confirmAnonymization: () => false, resolveTaskId })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(resolveTaskId).not.toHaveBeenCalled()
    expect(fetchMock).not.toHaveBeenCalled()
    expect(nodesOfType(lastEmitted(wrapper), 'image')).toHaveLength(0)
    expect(wrapper.find('.ProseMirror img').exists()).toBe(false)
    expect(wrapper.emitted('attachment-added')).toBeUndefined()
  })

  it('uploads nothing and shows no error of its own when the task cannot be created yet', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const confirm = vi.fn().mockReturnValue(true)
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Text')] }, confirmAnonymization: confirm, resolveTaskId: async () => null })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(fetchMock).not.toHaveBeenCalled()
    expect(nodesOfType(lastEmitted(wrapper), 'image')).toHaveLength(0)
    expect(wrapper.find('.ProseMirror img').exists()).toBe(false)
    expect(wrapper.find('[data-testid="rt-upload-error"]').exists()).toBe(false)
  })

  it('shows the error when the task creation fails', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const wrapper = await mountEditor({
      modelValue: null,
      confirmAnonymization: () => true,
      resolveTaskId: async () => {
        throw new Error('La création de la tâche a échoué.')
      },
    })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(fetchMock).not.toHaveBeenCalled()
    const error = wrapper.get('[data-testid="rt-upload-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain('La création de la tâche a échoué.')
    expect(wrapper.find('.ProseMirror img').exists()).toBe(false)
  })

  it('does not resolve the task again once taskId is given', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const resolveTaskId = vi.fn().mockResolvedValue(99)
    const wrapper = await mountEditor({ modelValue: null, taskId: 7, confirmAnonymization: () => true, resolveTaskId })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(resolveTaskId).not.toHaveBeenCalled()
    expect((fetchMock.mock.calls[0] as [string])[0]).toBe('/api/tasks/7/attachments')
  })
})
