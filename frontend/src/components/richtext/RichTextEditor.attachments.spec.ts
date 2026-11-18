import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import RichTextEditor from './RichTextEditor.vue'
import { anonymizationMessage, anonymizationRefusedMessage } from '@/api/attachments'

/**
 * TASK 086: RichTextEditor.vue, formatting and insertion of images and files.
 *
 * Contract added to the TASK 027 one (RichTextEditor.spec.ts):
 * - Formatting toolbar (editable mode): rt-bold, rt-italic, rt-bullet-list, rt-ordered-list,
 *   rt-blockquote, rt-code (inline code), rt-code-block, rt-heading.
 * - New props:
 *   - taskId?: number | null — the task owning the uploaded attachments. Without it and without
 *     resolveTaskId (TASK 113, RichTextEditor.creation.spec.ts: the creation form resolves a
 *     draft task before uploading), the image and file buttons are not rendered.
 *   - attachmentContext?: 'description' | 'dod' (default 'description') — context of the uploads.
 *   - confirmAnonymization?: AnonymizationConfirm (api/attachments.ts) — asked before every
 *     upload (TASK 087); defaults to window.confirm.
 * - With a taskId, in editable mode only: buttons rt-image and rt-file, each opening a hidden
 *   <input type="file"> (data-testid rt-image-input, rt-file-input). Choosing a file uploads it
 *   with uploadTaskAttachment(taskId, file, {context: attachmentContext, confirm}) — i.e. POST
 *   /api/tasks/{taskId}/attachments (multipart, anonymized = 1, context) — then inserts:
 *   - image: {type: 'image', attrs: {attachmentId: <id>, ...}}
 *   - file: {type: 'attachment', attrs: {attachmentId: <id>, name: <originalName>}}
 *   and emits update:modelValue with the new document, and `attachment-added` with the
 *   attachment JSON.
 * - A refused anonymization sends nothing and inserts nothing; TASK 198: [data-testid="rt-upload-error"]
 *   then signals it in French, naming the file (anonymizationRefusedMessage(file.name)).
 * - An upload failure inserts nothing and shows [data-testid="rt-upload-error"] (role alert)
 *   with the error message.
 * - Round trip: the JSON emitted by the editor, loaded again into an editor, gives back the
 *   same JSON (what the API stores and returns unchanged).
 */

type Doc = { type: string; content?: Doc[]; attrs?: Record<string, unknown>; text?: string; marks?: unknown[] }

interface ExposedEditor {
  getJSON: () => Doc
  commands: { insertContent: (content: unknown) => boolean }
}

const mounted: VueWrapper[] = []

async function mountEditor(props: Record<string, unknown>): Promise<VueWrapper> {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const wrapper = mount(RichTextEditor, { props: props as any, attachTo: document.body }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  await nextTick()
  return wrapper
}

function editorOf(wrapper: VueWrapper): ExposedEditor {
  const editor = (wrapper.vm as unknown as { editor: ExposedEditor | undefined }).editor
  expect(editor).toBeTruthy()
  return editor as ExposedEditor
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
  uploadedBy: { id: 1, name: 'Alice', avatar: null },
  createdAt: '2026-11-06T10:00:00+00:00',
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

describe('RichTextEditor: formatting', () => {
  it('offers lists, quotes and code in the toolbar', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Hello')] } })

    for (const testId of ['rt-bold', 'rt-italic', 'rt-bullet-list', 'rt-ordered-list', 'rt-blockquote', 'rt-code', 'rt-code-block', 'rt-heading']) {
      expect(wrapper.find(`[data-testid="${testId}"]`).exists(), testId).toBe(true)
    }
  })

  it('turns the current paragraph into a quote and emits it', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Quoted')] } })

    await wrapper.get('[data-testid="rt-blockquote"]').trigger('click')
    await nextTick()

    expect(nodesOfType(lastEmitted(wrapper), 'blockquote')).toHaveLength(1)
  })

  it('turns the current paragraph into a code block and emits it', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('npm ci')] } })

    await wrapper.get('[data-testid="rt-code-block"]').trigger('click')
    await nextTick()

    expect(nodesOfType(lastEmitted(wrapper), 'codeBlock')).toHaveLength(1)
  })

  it('turns the current paragraph into a numbered list and emits it', async () => {
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('First step')] } })

    await wrapper.get('[data-testid="rt-ordered-list"]').trigger('click')
    await nextTick()

    expect(nodesOfType(lastEmitted(wrapper), 'orderedList')).toHaveLength(1)
  })
})

describe('RichTextEditor: image and file buttons', () => {
  it('has no image or file button without a task nor resolveTaskId', async () => {
    const wrapper = await mountEditor({ modelValue: null })

    expect(wrapper.find('[data-testid="rt-image"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="rt-file"]').exists()).toBe(false)
  })

  it('has image and file buttons for an existing task', async () => {
    const wrapper = await mountEditor({ modelValue: null, taskId: 7 })

    expect(wrapper.find('[data-testid="rt-image"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="rt-file"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="rt-image-input"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="rt-file-input"]').exists()).toBe(true)
  })

  it('has no image or file button in read-only mode', async () => {
    const wrapper = await mountEditor({ modelValue: null, taskId: 7, editable: false })

    expect(wrapper.find('[data-testid="rt-image"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="rt-file"]').exists()).toBe(false)
  })

  it('the image button opens the image file picker', async () => {
    const wrapper = await mountEditor({ modelValue: null, taskId: 7 })
    const input = wrapper.get('[data-testid="rt-image-input"]').element as HTMLInputElement
    const click = vi.spyOn(input, 'click').mockImplementation(() => {})

    await wrapper.get('[data-testid="rt-image"]').trigger('click')

    expect(click).toHaveBeenCalledTimes(1)
  })
})

describe('RichTextEditor: inserting an image', () => {
  it('uploads the image in the description context after the anonymization confirmation, then inserts it', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const confirm = vi.fn().mockReturnValue(true)
    const wrapper = await mountEditor({
      modelValue: { type: 'doc', content: [paragraph('The error:')] },
      taskId: 7,
      attachmentContext: 'description',
      confirmAnonymization: confirm,
    })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('screen.png'))
    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/tasks/7/attachments')
    expect(init.method).toBe('POST')
    const form = init.body as FormData
    expect(form).toBeInstanceOf(FormData)
    expect(form.get('anonymized')).toBe('1')
    expect(form.get('context')).toBe('description')
    expect((form.get('file') as File).name).toBe('screen.png')

    const emitted = lastEmitted(wrapper)
    expect(nodesOfType(emitted, 'text').map((node) => node.text)).toContain('The error:')
    const images = nodesOfType(emitted, 'image')
    expect(images).toHaveLength(1)
    expect(images[0].attrs?.attachmentId).toBe(42)
    expect(wrapper.get('.ProseMirror img').attributes('src')).toBe('/api/attachments/42')
  })

  it('uploads in the dod context for the DoD editor', async () => {
    const fetchMock = mockFetch(201, attachmentJson({ id: 43, context: 'dod', url: '/api/attachments/43' }))
    const wrapper = await mountEditor({ modelValue: null, taskId: 9, attachmentContext: 'dod', confirmAnonymization: () => true })

    await chooseFile(wrapper, 'rt-image-input', png())

    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/tasks/9/attachments')
    expect((init.body as FormData).get('context')).toBe('dod')
    expect(nodesOfType(lastEmitted(wrapper), 'image')[0]?.attrs?.attachmentId).toBe(43)
  })

  it('emits attachment-added with the new attachment', async () => {
    mockFetch(201, attachmentJson())
    const wrapper = await mountEditor({ modelValue: null, taskId: 7, confirmAnonymization: () => true })

    await chooseFile(wrapper, 'rt-image-input', png())

    const events = wrapper.emitted('attachment-added') as unknown[][] | undefined
    expect(events).toHaveLength(1)
    expect(events?.[0][0]).toMatchObject({ id: 42, originalName: 'screen.png' })
  })

  it('accepts an asynchronous confirmation', async () => {
    mockFetch(201, attachmentJson())
    const wrapper = await mountEditor({ modelValue: null, taskId: 7, confirmAnonymization: async () => true })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(nodesOfType(lastEmitted(wrapper), 'image')).toHaveLength(1)
  })

  it('sends nothing and inserts nothing when the anonymization is not confirmed', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const confirm = vi.fn().mockReturnValue(false)
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Text')] }, taskId: 7, confirmAnonymization: confirm })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(fetchMock).not.toHaveBeenCalled()
    expect(nodesOfType(lastEmitted(wrapper), 'image')).toHaveLength(0)
    expect(wrapper.find('.ProseMirror img').exists()).toBe(false)
    expect(wrapper.emitted('attachment-added')).toBeUndefined()
  })

  it('signals the refused file in French (TASK 198)', async () => {
    mockFetch(201, attachmentJson())
    const wrapper = await mountEditor({ modelValue: null, taskId: 7, confirmAnonymization: () => false })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(wrapper.get('[data-testid="rt-upload-error"]').text()).toBe(anonymizationRefusedMessage('screen.png'))
    expect(anonymizationRefusedMessage('screen.png')).toBe("« screen.png » n'a pas été ajouté : anonymisation non confirmée.")
  })

  it('asks window.confirm by default', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = await mountEditor({ modelValue: null, taskId: 7 })

    await chooseFile(wrapper, 'rt-image-input', png())

    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('screen.png'))
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('shows the error and inserts nothing when the upload fails', async () => {
    mockFetch(422, { error: 'The file is too large.' })
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Text')] }, taskId: 7, confirmAnonymization: () => true })

    await chooseFile(wrapper, 'rt-image-input', png())

    const error = wrapper.get('[data-testid="rt-upload-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain('The file is too large.')
    expect(nodesOfType(lastEmitted(wrapper), 'image')).toHaveLength(0)
    expect(wrapper.find('.ProseMirror img').exists()).toBe(false)
  })
})

describe('RichTextEditor: inserting a file', () => {
  it('uploads the file and inserts an attachment node named after the file', async () => {
    const fetchMock = mockFetch(201, attachmentJson({ id: 44, originalName: 'spec.pdf', mimeType: 'application/pdf', url: '/api/attachments/44' }))
    const confirm = vi.fn().mockReturnValue(true)
    const wrapper = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('See:')] }, taskId: 7, confirmAnonymization: confirm })

    await chooseFile(wrapper, 'rt-file-input', pdf())

    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('spec.pdf'))
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toBe('/api/tasks/7/attachments')
    expect((init.body as FormData).get('context')).toBe('description')
    expect(((init.body as FormData).get('file') as File).name).toBe('spec.pdf')

    const files = nodesOfType(lastEmitted(wrapper), 'attachment')
    expect(files).toHaveLength(1)
    expect(files[0].attrs).toMatchObject({ attachmentId: 44, name: 'spec.pdf' })
    const link = wrapper.get('.ProseMirror a.rt-attachment')
    expect(link.attributes('href')).toBe('/api/attachments/44')
    expect(link.text()).toBe('spec.pdf')
  })

  it('sends nothing and inserts nothing when the anonymization is not confirmed', async () => {
    const fetchMock = mockFetch(201, attachmentJson())
    const wrapper = await mountEditor({ modelValue: null, taskId: 7, confirmAnonymization: () => false })

    await chooseFile(wrapper, 'rt-file-input', pdf())

    expect(fetchMock).not.toHaveBeenCalled()
    expect(nodesOfType(lastEmitted(wrapper), 'attachment')).toHaveLength(0)
  })
})

describe('RichTextEditor: round trip', () => {
  const richDocument: Doc = {
    type: 'doc',
    content: [
      { type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Contexte' }] },
      {
        type: 'paragraph',
        content: [
          { type: 'text', text: 'Bold', marks: [{ type: 'bold' }] },
          { type: 'text', text: ' and ' },
          { type: 'text', text: 'link', marks: [{ type: 'link', attrs: { href: 'https://example.com/a' } }] },
          { type: 'hardBreak' },
          { type: 'text', text: 'code()', marks: [{ type: 'code' }] },
        ],
      },
      { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph('Chrome')] }] },
      { type: 'orderedList', content: [{ type: 'listItem', content: [paragraph('Step')] }] },
      { type: 'blockquote', content: [paragraph('Quote « é »')] },
      { type: 'codeBlock', content: [{ type: 'text', text: 'line 1\n  line 2' }] },
      { type: 'image', attrs: { attachmentId: 12 } },
      { type: 'attachment', attrs: { attachmentId: 13, name: 'trace.txt' } },
      { type: 'horizontalRule' },
      // Last block is a paragraph: the trivial edit below types at its end.
      paragraph('End'),
    ],
  }

  it('gives back the same JSON once saved and reloaded', async () => {
    const first = await mountEditor({ modelValue: richDocument, taskId: 7 })
    // A trivial edit makes the editor emit its document, as before a save.
    editorOf(first).commands.insertContent(' ')
    await nextTick()
    const saved = lastEmitted(first)
    expect(saved).toBeTruthy()
    // The save goes through JSON (PATCH body, json column, GET response).
    const stored = JSON.parse(JSON.stringify(saved)) as Doc

    const reloaded = await mountEditor({ modelValue: stored, taskId: 7 })

    expect(editorOf(reloaded).getJSON()).toEqual(stored)
    expect(reloaded.emitted('update:modelValue')).toBeUndefined()
    for (const type of ['heading', 'bulletList', 'orderedList', 'blockquote', 'codeBlock', 'image', 'attachment', 'horizontalRule', 'hardBreak']) {
      expect(nodesOfType(stored, type).length, type).toBeGreaterThan(0)
    }
    expect(nodesOfType(stored, 'image')[0].attrs?.attachmentId).toBe(12)
    expect(nodesOfType(stored, 'attachment')[0].attrs).toMatchObject({ attachmentId: 13, name: 'trace.txt' })
  })

  it('keeps an inserted image identical after a reload', async () => {
    mockFetch(201, attachmentJson())
    const first = await mountEditor({ modelValue: { type: 'doc', content: [paragraph('Before')] }, taskId: 7, confirmAnonymization: () => true })
    await chooseFile(first, 'rt-image-input', png())
    const stored = JSON.parse(JSON.stringify(lastEmitted(first))) as Doc

    const reloaded = await mountEditor({ modelValue: stored, taskId: 7, editable: false })

    expect(editorOf(reloaded).getJSON()).toEqual(stored)
    expect(reloaded.get('.ProseMirror img').attributes('src')).toBe('/api/attachments/42')
  })
})
