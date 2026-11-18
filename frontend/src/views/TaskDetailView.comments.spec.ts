import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { installCommentBackend } from '../testing/fakeCommentBackend'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'
import { formatDateTime } from '../components/display/frenchDisplay'

/**
 * TASK 088: comments of a task in the task detail page (/tasks/:id): form, edition and deletion
 * by the author.
 *
 * Contract used by these tests (API of TASK 030, see tests/Functional/Comments/CommentApiTest.php):
 * - The current developer is the one of GET /api/me (id 1, "Bob" in the fake account backend).
 * - Each comment, [data-testid="task-detail-comment-<id>"], shows the author name, its content
 *   rendered rich and read only (RichTextView) and its creation date in a
 *   <time datetime="<createdAt>"> element.
 * - Comment form [data-testid="comment-form"], always present (any developer, blocked task, task
 *   of the active sprint: it does not depend on `detail.actions`):
 *   - a RichTextEditor (v-model, editable) for the content;
 *   - a file input [data-testid="comment-form-files"] (several files: images and other files);
 *   - [data-testid="comment-form-submit"]: when files are chosen, window.confirm asks the
 *     anonymization confirmation (anonymizationMessage(file.name) of api/attachments.ts) BEFORE any
 *     request: refused -> nothing is sent. Then POST /api/tasks/{id}/comments {"content"}; for
 *     each file POST /api/comments/{newId}/attachments (multipart "file" + "anonymized=1"); then,
 *     when files were uploaded, PATCH /api/comments/{newId} {"content"} with the content followed
 *     by an {type: 'image', attrs: {attachmentId}} node per image (mimeType image/*) and an
 *     {type: 'attachment', attrs: {attachmentId, name}} node per other file. The new comment is
 *     then shown and the form is emptied.
 *   - On failure: the API message in [data-testid="comment-form-error"], the content is kept.
 * - Author only (comment.author.id === current developer id); nothing for the others:
 *   - [data-testid="comment-edit-<id>"] opens a RichTextEditor (modelValue = the comment content)
 *     inside [data-testid="comment-edit-editor-<id>"]; [data-testid="comment-edit-save-<id>"]
 *     sends PATCH /api/comments/{id} {"content"} and shows the saved comment;
 *     [data-testid="comment-edit-cancel-<id>"] closes without request; a failure shows the API
 *     message in [data-testid="comment-edit-error-<id>"].
 *   - [data-testid="comment-delete-<id>"] is the trigger of a ConfirmedAction: the
 *     [data-testid="confirm-dialog"] says that the comment, its images and its attachments are
 *     deleted for good; [data-testid="confirm-dialog-confirm"] sends DELETE /api/comments/{id}
 *     and removes the comment; [data-testid="confirm-dialog-cancel"] sends nothing.
 * - Commenting never touches the approvals (no approval request, counter unchanged).
 */

type Doc = Record<string, unknown>
const text = (value: string, marks?: Doc[]): Doc => (marks ? { type: 'text', text: value, marks } : { type: 'text', text: value })
const paragraph = (...content: Doc[]): Doc => ({ type: 'paragraph', content })
const doc = (...content: Doc[]): Doc => ({ type: 'doc', content })

const ME = { id: 1, name: 'Bob', avatar: null }

function comment(id: number, author: typeof ME, content: Doc, createdAt = '2026-10-03T08:00:00.000+00:00'): Doc {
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

function formEditor(wrapper: VueWrapper) {
  const editor = wrapper.get('[data-testid="comment-form"]').findComponent(RichTextEditor)
  expect(editor.exists()).toBe(true)
  return editor
}

async function typeComment(wrapper: VueWrapper, content: Doc): Promise<void> {
  formEditor(wrapper).vm.$emit('update:modelValue', content)
  await nextTick()
}

async function chooseFiles(wrapper: VueWrapper, files: File[]): Promise<void> {
  const input = wrapper.get('[data-testid="comment-form-files"]')
  Object.defineProperty(input.element, 'files', { value: files, configurable: true })
  await input.trigger('change')
  await nextTick()
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

async function openTask(detail: Doc, id = 7) {
  installAccountBackend()
  const tasks = installTaskBackend({ details: { [id]: detail } })
  const comments = installCommentBackend(tasks.backend, { currentDeveloper: ME })
  const { wrapper } = await mountApp(`/tasks/${id}`)
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return { wrapper, calls: comments.calls, allCalls: tasks.calls, commentBackend: comments.backend }
}

describe('task comments (TASK 088)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('display', () => {
    it('shows each comment with its author, its date and its rich content', async () => {
      const { wrapper } = await openTask(
        taskDetail(7, {
          comments: [
            comment(90, ME, doc(paragraph(text('Mine '), text('bold', [{ type: 'bold' }])))),
            comment(91, CAROL, doc(paragraph(text('From Carol'))), '2026-10-04T09:30:00.000+00:00'),
          ],
        }),
      )

      const mine = wrapper.get('[data-testid="task-detail-comment-90"]')
      expect(mine.text()).toContain('Bob')
      expect(mine.get('strong').text()).toBe('bold')
      expect(mine.find('time[datetime="2026-10-03T08:00:00.000+00:00"]').exists()).toBe(true)

      const carol = wrapper.get('[data-testid="task-detail-comment-91"]')
      expect(carol.text()).toContain('Carol')
      expect(carol.text()).toContain('From Carol')
      expect(carol.find('time[datetime="2026-10-04T09:30:00.000+00:00"]').exists()).toBe(true)
    })

    it('shows the comment date in French local time, like the blockages, not the raw ISO date', async () => {
      const createdAt = '2026-10-04T09:30:00.000+00:00'
      const { wrapper } = await openTask(taskDetail(7, { comments: [comment(91, CAROL, doc(paragraph(text('From Carol'))), createdAt)] }))

      const time = wrapper.get('[data-testid="task-detail-comment-91"] time')
      expect(time.attributes('datetime')).toBe(createdAt)
      expect(time.text()).toBe(formatDateTime(createdAt))
      expect(time.text()).toMatch(/^04\/10\/2026 \d{2}:\d{2}$/)
      expect(time.text()).not.toContain('T09:30')
    })
  })

  describe('form', () => {
    it('offers a rich comment form to any developer, even without any task action', async () => {
      const { wrapper } = await openTask(taskDetail(7, { actions: noActions() }))

      expect(wrapper.find('[data-testid="comment-form"]').exists()).toBe(true)
      expect(formEditor(wrapper).props('editable')).not.toBe(false)
      expect(wrapper.find('[data-testid="comment-form-files"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="comment-form-submit"]').exists()).toBe(true)
    })

    it.each([
      ['a blocked task', { blocked: true, actions: noActions({ unblock: true }) }],
      ['a task of the active sprint', { status: 'in_progress', actions: noActions({ statusTargets: ['todo', 'done'], block: true }) }],
      ['a blocked task of the active sprint', { status: 'in_progress', blocked: true, actions: noActions({ unblock: true }) }],
    ])('comments %s', async (_label, overrides) => {
      const { wrapper, calls } = await openTask(taskDetail(7, overrides))
      const content = doc(paragraph(text('Still waiting for the API')))

      await typeComment(wrapper, content)
      await click(wrapper, 'comment-form-submit')

      const posts = callsTo(calls, 'POST', '/api/tasks/7/comments')
      expect(posts).toHaveLength(1)
      expect(posts[0].body).toEqual({ content })
      const created = wrapper.get('[data-testid="task-detail-comment-500"]')
      expect(created.text()).toContain('Still waiting for the API')
      expect(created.text()).toContain('Bob')
    })

    it('sends the rich content as a TipTap document and empties the form', async () => {
      const { wrapper, calls } = await openTask(taskDetail(7))
      const content = doc(
        paragraph(text('Root cause: '), text('timeout', [{ type: 'bold' }])),
        { type: 'bulletList', content: [{ type: 'listItem', content: [paragraph(text('retry'))] }] },
      )

      await typeComment(wrapper, content)
      await click(wrapper, 'comment-form-submit')

      expect(callsTo(calls, 'POST', '/api/tasks/7/comments')[0].body).toEqual({ content })
      const created = wrapper.get('[data-testid="task-detail-comment-500"]')
      expect(created.get('strong').text()).toBe('timeout')
      expect(created.get('li').text()).toBe('retry')
      expect(formEditor(wrapper).props('modelValue')).toBeNull()
      expect(wrapper.find('[data-testid="comment-form-error"]').exists()).toBe(false)
    })

    it('uploads images and files to the new comment, then references them in its content', async () => {
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
      const { wrapper, calls } = await openTask(taskDetail(7))

      await typeComment(wrapper, doc(paragraph(text('Screenshot and logs'))))
      await chooseFiles(wrapper, [
        new File(['png'], 'screen.png', { type: 'image/png' }),
        new File(['some logs'], 'logs.txt', { type: 'text/plain' }),
      ])
      await click(wrapper, 'comment-form-submit')

      expect(confirm).toHaveBeenCalled()
      expect(callsTo(calls, 'POST', '/api/tasks/7/comments')).toHaveLength(1)
      const uploads = callsTo(calls, 'POST', '/api/comments/500/attachments')
      expect(uploads).toHaveLength(2)
      for (const upload of uploads) {
        expect(upload.body).toBeInstanceOf(FormData)
        expect((upload.body as FormData).get('anonymized')).toBe('1')
      }
      expect(uploads.map((upload) => ((upload.body as FormData).get('file') as File).name).sort()).toEqual(['logs.txt', 'screen.png'])

      // Created first, then the uploaded attachments are referenced by an edit of the comment.
      const order = calls.map((call) => `${call.method} ${call.url}`)
      expect(order.indexOf('POST /api/tasks/7/comments')).toBeLessThan(order.indexOf('POST /api/comments/500/attachments'))
      const patches = callsTo(calls, 'PATCH', '/api/comments/500')
      expect(patches).toHaveLength(1)
      expect(order.lastIndexOf('POST /api/comments/500/attachments')).toBeLessThan(order.indexOf('PATCH /api/comments/500'))

      const pngId = uploads.findIndex((upload) => ((upload.body as FormData).get('file') as File).name === 'screen.png') + 800
      const logsId = pngId === 800 ? 801 : 800
      const content = (patches[0].body as { content: Doc }).content
      expect(nodesOfType(content, 'text').map((node) => node.text).join(' ')).toContain('Screenshot and logs')
      expect(nodesOfType(content, 'image').map((node) => (node.attrs as Doc).attachmentId)).toEqual([pngId])
      expect(nodesOfType(content, 'attachment').map((node) => (node.attrs as Doc).attachmentId)).toEqual([logsId])

      const created = wrapper.get('[data-testid="task-detail-comment-500"]')
      expect(created.find(`img[src="/api/attachments/${pngId}"]`).exists()).toBe(true)
      expect(created.find(`a[href="/api/attachments/${logsId}"]`).exists()).toBe(true)
    })

    it('sends nothing when the anonymization of the files is not confirmed', async () => {
      vi.spyOn(window, 'confirm').mockReturnValue(false)
      const { wrapper, calls } = await openTask(taskDetail(7))
      const content = doc(paragraph(text('With a file')))

      await typeComment(wrapper, content)
      await chooseFiles(wrapper, [new File(['png'], 'screen.png', { type: 'image/png' })])
      await click(wrapper, 'comment-form-submit')

      expect(calls.filter((call) => call.method !== 'GET')).toEqual([])
      expect(wrapper.find('[data-testid="task-detail-comment-500"]').exists()).toBe(false)
      expect(formEditor(wrapper).props('modelValue')).toEqual(content)
    })

    it('shows the API error and keeps the content', async () => {
      const { wrapper, commentBackend } = await openTask(taskDetail(7))
      const content = doc(paragraph(text('Refused')))

      await typeComment(wrapper, content)
      commentBackend.failures['POST /api/tasks/7/comments'] = { status: 422, error: 'content: node type "video" is not allowed' }
      await click(wrapper, 'comment-form-submit')

      expect(wrapper.get('[data-testid="comment-form-error"]').text()).toContain('node type "video" is not allowed')
      expect(wrapper.find('[data-testid="task-detail-comment-500"]').exists()).toBe(false)
      expect(formEditor(wrapper).props('modelValue')).toEqual(content)
    })

    it('never touches the approvals of the task', async () => {
      const { wrapper, allCalls, calls } = await openTask(
        taskDetail(7, {
          approvalCount: 1,
          requiredApprovals: 2,
          approvals: [{ id: 4, name: 'Dave', avatar: null }],
          comments: [comment(90, ME, doc(paragraph(text('Old'))))],
        }),
      )
      const before = wrapper.get('[data-testid="task-detail-approval-count"]').text()

      await typeComment(wrapper, doc(paragraph(text('Looks good'))))
      await click(wrapper, 'comment-form-submit')
      await click(wrapper, 'comment-delete-90')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe(before)
      expect(wrapper.find('[data-testid="task-detail-approval-4"]').exists()).toBe(true)
      expect([...allCalls, ...calls].filter((call) => /approv/i.test(call.url))).toEqual([])
    })
  })

  describe('author actions', () => {
    const twoComments = () =>
      taskDetail(7, {
        comments: [comment(90, ME, doc(paragraph(text('My comment')))), comment(91, CAROL, doc(paragraph(text('Carol comment'))))],
      })

    it('offers the edition and the deletion of their own comments only', async () => {
      const { wrapper } = await openTask(twoComments())

      expect(wrapper.find('[data-testid="comment-edit-90"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="comment-delete-90"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="comment-edit-91"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="comment-delete-91"]').exists()).toBe(false)
      const carol = wrapper.get('[data-testid="task-detail-comment-91"]')
      expect(carol.findAll('button')).toHaveLength(0)
    })

    it('offers no action on comments of others, even when the developer created the task', async () => {
      const { wrapper } = await openTask(
        taskDetail(7, { creator: ME, comments: [comment(91, CAROL, doc(paragraph(text('Carol comment'))))] }),
      )

      expect(wrapper.get('[data-testid="task-detail-comment-91"]').findAll('button')).toHaveLength(0)
    })

    it('edits their comment with the rich editor', async () => {
      const { wrapper, calls } = await openTask(twoComments())

      await click(wrapper, 'comment-edit-90')
      const editor = wrapper.get('[data-testid="comment-edit-editor-90"]').findComponent(RichTextEditor)
      expect(editor.exists()).toBe(true)
      expect(editor.props('modelValue')).toEqual(doc(paragraph(text('My comment'))))
      expect(editor.props('editable')).not.toBe(false)

      const edited = doc(paragraph(text('Edited '), text('comment', [{ type: 'italic' }])))
      editor.vm.$emit('update:modelValue', edited)
      await nextTick()
      await click(wrapper, 'comment-edit-save-90')

      const patches = callsTo(calls, 'PATCH', '/api/comments/90')
      expect(patches).toHaveLength(1)
      expect(patches[0].body).toEqual({ content: edited })
      expect(wrapper.find('[data-testid="comment-edit-editor-90"]').exists()).toBe(false)
      const shown = wrapper.get('[data-testid="task-detail-comment-90"]')
      expect(shown.get('em').text()).toBe('comment')
      expect(shown.text()).not.toContain('My comment')
    })

    it('cancels the edition without request', async () => {
      const { wrapper, calls } = await openTask(twoComments())

      await click(wrapper, 'comment-edit-90')
      wrapper.get('[data-testid="comment-edit-editor-90"]').findComponent(RichTextEditor).vm.$emit('update:modelValue', doc(paragraph(text('Draft'))))
      await nextTick()
      await click(wrapper, 'comment-edit-cancel-90')

      expect(callsTo(calls, 'PATCH', '/api/comments/90')).toEqual([])
      expect(wrapper.find('[data-testid="comment-edit-editor-90"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-comment-90"]').text()).toContain('My comment')
    })

    it('shows the API error of a refused edition', async () => {
      const { wrapper, commentBackend } = await openTask(twoComments())

      await click(wrapper, 'comment-edit-90')
      wrapper.get('[data-testid="comment-edit-editor-90"]').findComponent(RichTextEditor).vm.$emit('update:modelValue', doc(paragraph(text('Edited'))))
      await nextTick()
      commentBackend.failures['PATCH /api/comments/90'] = { status: 403, error: 'Only the author of a comment may change it.' }
      await click(wrapper, 'comment-edit-save-90')

      expect(wrapper.get('[data-testid="comment-edit-error-90"]').text()).toContain('Only the author of a comment may change it.')
    })

    it('asks a confirmation announcing the permanent deletion of images and attachments', async () => {
      const { wrapper, calls } = await openTask(twoComments())

      await click(wrapper, 'comment-delete-90')

      const dialog = wrapper.get('[data-testid="confirm-dialog"]')
      expect(dialog.text()).toMatch(/définitiv|permanent|irréversible/i)
      expect(dialog.text()).toMatch(/image/i)
      expect(dialog.text()).toMatch(/pièces? jointes?|attachments?|fichiers?/i)
      expect(callsTo(calls, 'DELETE', '/api/comments/90')).toEqual([])

      await click(wrapper, 'confirm-dialog-cancel')
      expect(callsTo(calls, 'DELETE', '/api/comments/90')).toEqual([])
      expect(wrapper.find('[data-testid="task-detail-comment-90"]').exists()).toBe(true)
    })

    it('deletes their comment once confirmed', async () => {
      const { wrapper, calls } = await openTask(twoComments())

      await click(wrapper, 'comment-delete-90')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(callsTo(calls, 'DELETE', '/api/comments/90')).toHaveLength(1)
      expect(wrapper.find('[data-testid="task-detail-comment-90"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="task-detail-comment-91"]').exists()).toBe(true)
    })
  })
})
