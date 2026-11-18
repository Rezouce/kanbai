import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, installTaskBackend, taskDetail } from '../testing/fakeTaskBackend'
import { installCommentBackend } from '../testing/fakeCommentBackend'
import { anonymizationMessage, anonymizationRefusedMessage } from '../api/attachments'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'

/**
 * TASK 165: files of the comments in the task detail page (TaskComments.vue).
 *
 * - A comment made of files only (no text) can be published: the files are attached to it and
 *   referenced by its content. A truly empty comment (no text, no file) is still refused.
 * - The comment editors (creation and edition) offer the same Image and File buttons as the
 *   description (rt-image / rt-file, hidden inputs rt-image-input / rt-file-input), each addition
 *   asking the anonymization confirmation (window.confirm with anonymizationMessage(file.name)) and
 *   uploading the file as an attachment of the comment (POST /api/comments/{id}/attachments).
 * - The files chosen in [data-testid="comment-form-files"] are confirmed one by one: a refused
 *   file is not sent, the others are.
 * - TASK 198: each confirmation is in French and names its file (anonymizationMessage); every
 *   refused file is signalled by name in [data-testid="comment-form-refused"]
 *   (anonymizationRefusedMessage), in the form and in the editors (rt-upload-error).
 */

type Doc = Record<string, unknown>
const text = (value: string): Doc => ({ type: 'text', text: value })
const paragraph = (...content: Doc[]): Doc => ({ type: 'paragraph', content })
const doc = (...content: Doc[]): Doc => ({ type: 'doc', content })

const ME = { id: 1, name: 'Bob', avatar: null }

function comment(id: number, author: typeof ME, content: Doc): Doc {
  const createdAt = '2026-10-03T08:00:00.000+00:00'
  return { id, author, content, attachments: [], sprintOccurrence: null, createdAt, updatedAt: createdAt }
}

interface Call {
  method: string
  url: string
  body: unknown
}

function callsTo(calls: Call[], method: string, path: string): Call[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === path)
}

function nodesOfType(node: unknown, type: string): Doc[] {
  if (!node || typeof node !== 'object') {
    return []
  }
  const current = node as Doc
  const found: Doc[] = current.type === type ? [current] : []
  for (const child of (current.content as Doc[] | undefined) ?? []) {
    found.push(...nodesOfType(child, type))
  }
  return found
}

const uploadedName = (call: Call): string => ((call.body as FormData).get('file') as File).name

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
  await flushPromises()
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await settle()
}

async function chooseFiles(wrapper: VueWrapper, files: File[]): Promise<void> {
  const input = wrapper.get('[data-testid="comment-form-files"]')
  Object.defineProperty(input.element, 'files', { value: files, configurable: true })
  await input.trigger('change')
  await nextTick()
}

async function chooseInEditor(scope: ReturnType<VueWrapper['get']>, inputTestId: string, file: File): Promise<void> {
  const input = scope.get(`[data-testid="${inputTestId}"]`)
  expect((input.element as HTMLInputElement).type).toBe('file')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  await input.trigger('change')
  await settle()
}

async function openTask(detail: Doc, id = 7) {
  installAccountBackend()
  const tasks = installTaskBackend({ details: { [id]: detail } })
  const comments = installCommentBackend(tasks.backend, { currentDeveloper: ME })
  const { wrapper } = await mountApp(`/tasks/${id}`)
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return { wrapper, calls: comments.calls, allCalls: tasks.calls }
}

const png = () => new File([new Uint8Array([0x89, 0x50, 0x4e, 0x47])], 'screen.png', { type: 'image/png' })
const logs = () => new File(['some logs'], 'logs.txt', { type: 'text/plain' })

describe('comment files (TASK 165)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('comment made of files only', () => {
    it('publishes a comment with a file and no text, the file being attached to it', async () => {
      vi.spyOn(window, 'confirm').mockReturnValue(true)
      const { wrapper, calls } = await openTask(taskDetail(7))

      await chooseFiles(wrapper, [logs()])
      await click(wrapper, 'comment-form-submit')

      expect(wrapper.find('[data-testid="comment-form-error"]').exists()).toBe(false)
      expect(callsTo(calls, 'POST', '/api/tasks/7/comments')).toHaveLength(1)
      const uploads = callsTo(calls, 'POST', '/api/comments/500/attachments')
      expect(uploads.map(uploadedName)).toEqual(['logs.txt'])
      expect((uploads[0].body as FormData).get('anonymized')).toBe('1')

      // The final content references the attached file.
      const patches = callsTo(calls, 'PATCH', '/api/comments/500')
      expect(patches.length).toBeGreaterThan(0)
      const content = (patches[patches.length - 1].body as { content: Doc }).content
      expect(nodesOfType(content, 'attachment').map((node) => (node.attrs as Doc).attachmentId)).toEqual([800])

      const created = wrapper.get('[data-testid="task-detail-comment-500"]')
      expect(created.find('a[href="/api/attachments/800"]').exists()).toBe(true)
    })

    it('still refuses a truly empty comment', async () => {
      const { wrapper, calls } = await openTask(taskDetail(7))

      await click(wrapper, 'comment-form-submit')

      expect(wrapper.find('[data-testid="comment-form-error"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="task-detail-comment-500"]').exists()).toBe(false)
      expect(calls.filter((call) => call.url.includes('/attachments'))).toEqual([])
    })
  })

  describe('one confirmation per file', () => {
    it('asks one confirmation per chosen file and sends only the confirmed ones', async () => {
      const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(true).mockReturnValueOnce(false)
      const { wrapper, calls } = await openTask(taskDetail(7))

      formEditor(wrapper).vm.$emit('update:modelValue', doc(paragraph(text('Two files'))))
      await nextTick()
      await chooseFiles(wrapper, [png(), logs()])
      await click(wrapper, 'comment-form-submit')

      expect(confirm).toHaveBeenCalledTimes(2)
      expect(confirm.mock.calls.map((args) => args[0])).toEqual([anonymizationMessage('screen.png'), anonymizationMessage('logs.txt')])
      const uploads = callsTo(calls, 'POST', '/api/comments/500/attachments')
      expect(uploads.map(uploadedName)).toEqual(['screen.png'])
      // TASK 198: the refused file is signalled, by name, once the comment is published.
      const refused = wrapper.get('[data-testid="comment-form-refused"]')
      expect(refused.text()).toContain(anonymizationRefusedMessage('logs.txt'))
      expect(refused.text()).not.toContain('screen.png')

      const patches = callsTo(calls, 'PATCH', '/api/comments/500')
      const content = (patches[patches.length - 1].body as { content: Doc }).content
      expect(nodesOfType(content, 'image').map((node) => (node.attrs as Doc).attachmentId)).toEqual([800])
      expect(nodesOfType(content, 'attachment')).toEqual([])
      expect(nodesOfType(content, 'text').map((node) => node.text).join(' ')).toContain('Two files')
    })

    it('signals every refused file and sends nothing when all of them are refused (TASK 198)', async () => {
      vi.spyOn(window, 'confirm').mockReturnValue(false)
      const { wrapper, calls } = await openTask(taskDetail(7))

      await chooseFiles(wrapper, [png(), logs()])
      await click(wrapper, 'comment-form-submit')

      expect(calls.filter((call) => call.method !== 'GET')).toEqual([])
      const refused = wrapper.get('[data-testid="comment-form-refused"]').text()
      expect(refused).toContain(anonymizationRefusedMessage('screen.png'))
      expect(refused).toContain(anonymizationRefusedMessage('logs.txt'))
    })
  })

  describe('image and file buttons of the editors', () => {
    const twoComments = () =>
      taskDetail(7, {
        comments: [comment(90, ME, doc(paragraph(text('My comment')))), comment(91, CAROL, doc(paragraph(text('Carol comment'))))],
      })

    it('inserts an image while editing a comment, after the anonymization confirmation', async () => {
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
      const { wrapper, calls } = await openTask(twoComments())

      await click(wrapper, 'comment-edit-90')
      const scope = wrapper.get('[data-testid="comment-edit-editor-90"]')
      expect(scope.find('[data-testid="rt-image"]').exists()).toBe(true)
      expect(scope.find('[data-testid="rt-file"]').exists()).toBe(true)

      await chooseInEditor(scope, 'rt-image-input', png())

      expect(confirm).toHaveBeenCalledTimes(1)
      expect(confirm).toHaveBeenCalledWith(anonymizationMessage('screen.png'))
      const uploads = callsTo(calls, 'POST', '/api/comments/90/attachments')
      expect(uploads.map(uploadedName)).toEqual(['screen.png'])
      expect((uploads[0].body as FormData).get('anonymized')).toBe('1')
      // A comment file never goes to the task attachments.
      expect(callsTo(calls, 'POST', '/api/tasks/7/attachments')).toEqual([])

      await click(wrapper, 'comment-edit-save-90')

      const patches = callsTo(calls, 'PATCH', '/api/comments/90')
      expect(patches).toHaveLength(1)
      const content = (patches[0].body as { content: Doc }).content
      expect(nodesOfType(content, 'image').map((node) => (node.attrs as Doc).attachmentId)).toEqual([800])
      expect(nodesOfType(content, 'text').map((node) => node.text).join(' ')).toContain('My comment')
      expect(wrapper.get('[data-testid="task-detail-comment-90"]').find('img[src="/api/attachments/800"]').exists()).toBe(true)
    })

    it('sends nothing when the image of an edited comment is not confirmed', async () => {
      vi.spyOn(window, 'confirm').mockReturnValue(false)
      const { wrapper, calls } = await openTask(twoComments())

      await click(wrapper, 'comment-edit-90')
      const scope = wrapper.get('[data-testid="comment-edit-editor-90"]')
      await chooseInEditor(scope, 'rt-image-input', png())

      expect(calls.filter((call) => call.method !== 'GET')).toEqual([])
      const editor = scope.findComponent(RichTextEditor)
      expect(nodesOfType(editor.props('modelValue'), 'image')).toEqual([])
      // TASK 198: the refused file is signalled by name.
      expect(scope.get('[data-testid="rt-upload-error"]').text()).toBe(anonymizationRefusedMessage('screen.png'))
    })

    it('offers the image and file buttons in the creation editor, a file alone making a comment', async () => {
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
      const { wrapper, calls } = await openTask(taskDetail(7))

      const form = wrapper.get('[data-testid="comment-form"]')
      expect(form.find('[data-testid="rt-image"]').exists()).toBe(true)
      expect(form.find('[data-testid="rt-file"]').exists()).toBe(true)

      await chooseInEditor(form, 'rt-file-input', logs())

      expect(confirm).toHaveBeenCalledTimes(1)
      expect(confirm).toHaveBeenCalledWith(anonymizationMessage('logs.txt'))
      expect(callsTo(calls, 'POST', '/api/comments/500/attachments').map(uploadedName)).toEqual(['logs.txt'])
      expect(nodesOfType(formEditor(wrapper).props('modelValue'), 'attachment').map((node) => (node.attrs as Doc).attachmentId)).toEqual([800])

      await click(wrapper, 'comment-form-submit')

      expect(wrapper.find('[data-testid="comment-form-error"]').exists()).toBe(false)
      expect(callsTo(calls, 'POST', '/api/tasks/7/comments')).toHaveLength(1)
      const patches = callsTo(calls, 'PATCH', '/api/comments/500')
      expect(patches.length).toBeGreaterThan(0)
      const content = (patches[patches.length - 1].body as { content: Doc }).content
      expect(nodesOfType(content, 'attachment').map((node) => (node.attrs as Doc).attachmentId)).toEqual([800])
      expect(wrapper.findAll('[data-testid="task-detail-comment-500"]')).toHaveLength(1)
      expect(wrapper.get('[data-testid="task-detail-comment-500"]').find('a[href="/api/attachments/800"]').exists()).toBe(true)
      expect(formEditor(wrapper).props('modelValue')).toBeNull()
    })

    it('creates nothing when the file of the creation editor is not confirmed', async () => {
      vi.spyOn(window, 'confirm').mockReturnValue(false)
      const { wrapper, calls } = await openTask(taskDetail(7))

      await chooseInEditor(wrapper.get('[data-testid="comment-form"]'), 'rt-image-input', png())

      expect(calls.filter((call) => call.method !== 'GET')).toEqual([])
    })
  })
})

function formEditor(wrapper: VueWrapper) {
  const editor = wrapper.get('[data-testid="comment-form"]').findComponent(RichTextEditor)
  expect(editor.exists()).toBe(true)
  return editor
}
