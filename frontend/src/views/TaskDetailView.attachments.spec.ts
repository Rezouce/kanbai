import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { attachment, installAttachmentBackend, type FakeAttachmentBackend } from '../testing/fakeAttachmentBackend'
import ConfirmedAction from '../components/confirm/ConfirmedAction.vue'
import { consequencesOf } from '../components/confirm/sensitiveOperations'

/**
 * TASK 087: direct attachments of a task in the task detail page (/tasks/:id): add, replace and
 * delete, each new file behind the anonymization confirmation (ConfirmedAction).
 *
 * Contract used by these tests (API of TASK 029, see api/attachments.ts and
 * tests/Functional/TaskAttachments/TaskAttachmentsApiTest.php):
 * - The list [data-testid="task-detail-attachments"] keeps its download links
 *   [data-testid="task-detail-attachment-<id>"] (href = attachment.url), whatever the actions.
 * - The controls follow the modification rules of the task: they are rendered iff
 *   `detail.actions.edit` is true (false in an active sprint, for an archived task...). The
 *   backend checks again (409 in an active sprint), its message is shown.
 * - Add: a file input [data-testid="attachment-add-file"], then the trigger of a ConfirmedAction
 *   [data-testid="attachment-add"]. Its [data-testid="confirm-dialog"] asks to confirm that the
 *   content of the file is anonymized (Kanbai anonymizes nothing). [data-testid="confirm-dialog-confirm"]
 *   sends POST /api/tasks/{id}/attachments (multipart "file" + "anonymized=1" + "context=task")
 *   and shows the new attachment; [data-testid="confirm-dialog-cancel"] sends nothing and adds
 *   nothing. The confirmation is the dialog (no window.confirm).
 * - Replace, per attachment: a file input [data-testid="attachment-replace-file-<id>"], then the
 *   ConfirmedAction trigger [data-testid="attachment-replace-<id>"], same anonymization dialog;
 *   confirmed: POST /api/attachments/{id}/replace (multipart "file" + "anonymized=1"), the new
 *   attachment takes the place of the old one; cancelled: nothing sent.
 * - Delete, per attachment: the ConfirmedAction trigger [data-testid="attachment-delete-<id>"];
 *   confirmed: DELETE /api/attachments/{id} and the attachment disappears; cancelled: nothing.
 * - A refusal of the API shows its message ([data-testid="confirmed-action-error"]) and leaves
 *   the list unchanged.
 * - After a deletion or a replacement the detail shows the approvals as the backend left them
 *   (reset for a Ready for work task in the backlog); an upload never touches them.
 * - No format limit on the client side: any file type can be chosen and sent.
 */

type Doc = Record<string, unknown>

interface Call {
  method: string
  url: string
  body: unknown
}

function callsTo(calls: Call[], method: string, path: string): Call[] {
  return calls.filter((call) => call.method === method && call.url.split('?')[0] === path)
}

async function chooseFile(wrapper: VueWrapper, testId: string, file: File): Promise<void> {
  const input = wrapper.get(`[data-testid="${testId}"]`)
  expect(input.element.tagName).toBe('INPUT')
  expect(input.attributes('type')).toBe('file')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  await input.trigger('change')
  await nextTick()
}

async function click(wrapper: VueWrapper, testId: string): Promise<void> {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

function attachmentNames(wrapper: VueWrapper): string[] {
  return wrapper
    .get('[data-testid="task-detail-attachments"]')
    .findAll('a[data-testid^="task-detail-attachment-"]')
    .map((link) => link.text())
}

async function openTask(detail: Doc, options: Partial<FakeAttachmentBackend> = {}, id = 7) {
  installAccountBackend()
  const tasks = installTaskBackend({ details: { [id]: detail } })
  const attachments = installAttachmentBackend(tasks.backend, options)
  const { wrapper } = await mountApp(`/tasks/${id}`)
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return { wrapper, calls: attachments.calls as Call[], taskCalls: tasks.calls as Call[], backend: attachments.backend }
}

const editable = (overrides: Doc = {}) => taskDetail(7, { actions: noActions({ edit: true, attachments: true }), ...overrides })
const withNotes = (overrides: Doc = {}) => editable({ attachments: [attachment(60, 'notes.txt')], ...overrides })

describe('task attachments (TASK 087)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('add', () => {
    it('adds a file to the task once its anonymization is confirmed', async () => {
      const windowConfirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
      const { wrapper, calls } = await openTask(editable())

      await chooseFile(wrapper, 'attachment-add-file', new File(['some logs'], 'logs.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-add')

      const dialog = wrapper.get('[data-testid="confirm-dialog"]')
      expect(dialog.text()).toMatch(/anonymi[sz]/i)
      // TASK 198: the same French text as everywhere else, naming the file.
      expect(dialog.text()).toContain('Le contenu de « logs.txt » est-il anonymisé ?')
      for (const line of consequencesOf('anonymization', { fileName: 'logs.txt' })) {
        expect(dialog.text()).toContain(line)
      }
      expect(calls).toEqual([])

      await click(wrapper, 'confirm-dialog-confirm')

      const uploads = callsTo(calls, 'POST', '/api/tasks/7/attachments')
      expect(uploads).toHaveLength(1)
      const form = uploads[0].body as FormData
      expect(form).toBeInstanceOf(FormData)
      expect(form.get('anonymized')).toBe('1')
      expect(form.get('context')).toBe('task')
      expect((form.get('file') as File).name).toBe('logs.txt')
      expect(windowConfirm).not.toHaveBeenCalled()

      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
      const link = wrapper.get('[data-testid="task-detail-attachment-900"]')
      expect(link.text()).toBe('logs.txt')
      expect(link.attributes('href')).toBe('/api/attachments/900')
    })

    it('uses the ConfirmedAction component for the anonymization confirmation', async () => {
      const { wrapper } = await openTask(editable())

      const triggers = wrapper.findAllComponents(ConfirmedAction).filter((action) => action.find('[data-testid="attachment-add"]').exists())
      expect(triggers).toHaveLength(1)
      expect(triggers[0].props('consequences').join(' ')).toMatch(/anonymi[sz]/i)
    })

    it('adds nothing when the anonymization is not confirmed', async () => {
      const { wrapper, calls } = await openTask(withNotes())

      await chooseFile(wrapper, 'attachment-add-file', new File(['secret'], 'secret.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-add')
      await click(wrapper, 'confirm-dialog-cancel')

      expect(calls).toEqual([])
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
      expect(attachmentNames(wrapper)).toEqual(['notes.txt'])
    })

    it('asks the confirmation again for every new file', async () => {
      const { wrapper, calls } = await openTask(editable())

      await chooseFile(wrapper, 'attachment-add-file', new File(['a'], 'a.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-add')
      await click(wrapper, 'confirm-dialog-confirm')
      await chooseFile(wrapper, 'attachment-add-file', new File(['b'], 'b.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-add')

      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)
      expect(callsTo(calls, 'POST', '/api/tasks/7/attachments')).toHaveLength(1)

      await click(wrapper, 'confirm-dialog-cancel')
      expect(callsTo(calls, 'POST', '/api/tasks/7/attachments')).toHaveLength(1)
      expect(attachmentNames(wrapper)).toEqual(['a.txt'])
    })

    it.each([
      ['an executable', new File(['MZ'], 'setup.exe', { type: 'application/x-msdownload' })],
      ['an unknown extension', new File(['\u0000\u0001'], 'data.xyz', { type: '' })],
      ['an image', new File(['png'], 'screen.png', { type: 'image/png' })],
    ])('accepts any format (%s)', async (_label, file) => {
      const { wrapper, calls } = await openTask(editable())

      const input = wrapper.get('[data-testid="attachment-add-file"]')
      expect(input.attributes('accept')).toBeUndefined()
      await chooseFile(wrapper, 'attachment-add-file', file)
      await click(wrapper, 'attachment-add')
      await click(wrapper, 'confirm-dialog-confirm')

      const uploads = callsTo(calls, 'POST', '/api/tasks/7/attachments')
      expect(uploads).toHaveLength(1)
      expect(((uploads[0].body as FormData).get('file') as File).name).toBe(file.name)
      expect(attachmentNames(wrapper)).toEqual([file.name])
    })

    it('never touches the approvals', async () => {
      const { wrapper } = await openTask(
        editable({ readyForWork: true, approvalCount: 2, requiredApprovals: 2, approvals: [{ id: 4, name: 'Dave', avatar: null }, { id: 5, name: 'Eve', avatar: null }] }),
        { resetApprovalsOnChange: true },
      )

      await chooseFile(wrapper, 'attachment-add-file', new File(['x'], 'x.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-add')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('2 / 2')
      expect(wrapper.find('[data-testid="task-detail-approval-4"]').exists()).toBe(true)
    })

    it('shows the refusal of the API and adds nothing', async () => {
      const { wrapper, backend } = await openTask(withNotes())
      backend.failures['POST /api/tasks/7/attachments'] = { status: 409, error: 'The task "Task 7" is in an active sprint: it is locked.' }

      await chooseFile(wrapper, 'attachment-add-file', new File(['x'], 'x.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-add')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.text()).toContain('is in an active sprint: it is locked.')
      expect(wrapper.find('[data-testid="confirmed-action-error"]').exists()).toBe(true)
      expect(attachmentNames(wrapper)).toEqual(['notes.txt'])
    })
  })

  describe('replace', () => {
    it('replaces an attachment once the anonymization of the new file is confirmed', async () => {
      const { wrapper, calls } = await openTask(editable({ attachments: [attachment(60, 'v1.txt'), attachment(61, 'other.txt')] }))

      await chooseFile(wrapper, 'attachment-replace-file-60', new File(['version 2'], 'v2.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-replace-60')

      expect(wrapper.get('[data-testid="confirm-dialog"]').text()).toMatch(/anonymi[sz]/i)
      expect(wrapper.get('[data-testid="confirm-dialog"]').text()).toContain('Le contenu de « v2.txt » est-il anonymisé ?')
      expect(calls).toEqual([])

      await click(wrapper, 'confirm-dialog-confirm')

      const replacements = callsTo(calls, 'POST', '/api/attachments/60/replace')
      expect(replacements).toHaveLength(1)
      const form = replacements[0].body as FormData
      expect(form).toBeInstanceOf(FormData)
      expect(form.get('anonymized')).toBe('1')
      expect((form.get('file') as File).name).toBe('v2.txt')

      expect(wrapper.find('[data-testid="task-detail-attachment-60"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-attachment-900"]').attributes('href')).toBe('/api/attachments/900')
      expect(attachmentNames(wrapper)).toEqual(['v2.txt', 'other.txt'])
    })

    it('replaces nothing when the anonymization is not confirmed', async () => {
      const { wrapper, calls } = await openTask(withNotes())

      await chooseFile(wrapper, 'attachment-replace-file-60', new File(['v2'], 'v2.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-replace-60')
      await click(wrapper, 'confirm-dialog-cancel')

      expect(calls).toEqual([])
      expect(attachmentNames(wrapper)).toEqual(['notes.txt'])
    })

    it('shows the approvals as reset by the backend', async () => {
      const { wrapper } = await openTask(
        withNotes({ readyForWork: true, approvalCount: 2, requiredApprovals: 2, approvals: [{ id: 4, name: 'Dave', avatar: null }, { id: 5, name: 'Eve', avatar: null }] }),
        { resetApprovalsOnChange: true },
      )

      await chooseFile(wrapper, 'attachment-replace-file-60', new File(['v2'], 'v2.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-replace-60')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('0 / 2')
      expect(wrapper.find('[data-testid="task-detail-approval-4"]').exists()).toBe(false)
    })

    it('shows the refusal of the API and keeps the attachment', async () => {
      const { wrapper, backend } = await openTask(withNotes())
      backend.failures['POST /api/attachments/60/replace'] = { status: 409, error: 'The task "Task 7" is in an active sprint: it is locked.' }

      await chooseFile(wrapper, 'attachment-replace-file-60', new File(['v2'], 'v2.txt', { type: 'text/plain' }))
      await click(wrapper, 'attachment-replace-60')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.text()).toContain('is in an active sprint: it is locked.')
      expect(attachmentNames(wrapper)).toEqual(['notes.txt'])
    })
  })

  describe('delete', () => {
    it('deletes an attachment once confirmed', async () => {
      const { wrapper, calls } = await openTask(editable({ attachments: [attachment(60, 'gone.txt'), attachment(61, 'kept.txt')] }))

      await click(wrapper, 'attachment-delete-60')
      expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(true)
      expect(calls).toEqual([])

      await click(wrapper, 'confirm-dialog-confirm')

      expect(callsTo(calls, 'DELETE', '/api/attachments/60')).toHaveLength(1)
      expect(attachmentNames(wrapper)).toEqual(['kept.txt'])
    })

    it('deletes nothing when cancelled', async () => {
      const { wrapper, calls } = await openTask(withNotes())

      await click(wrapper, 'attachment-delete-60')
      await click(wrapper, 'confirm-dialog-cancel')

      expect(calls).toEqual([])
      expect(attachmentNames(wrapper)).toEqual(['notes.txt'])
    })

    it('shows the approvals as reset by the backend', async () => {
      const { wrapper } = await openTask(
        withNotes({ readyForWork: true, approvalCount: 1, requiredApprovals: 1, approvals: [{ id: 4, name: 'Dave', avatar: null }] }),
        { resetApprovalsOnChange: true },
      )

      await click(wrapper, 'attachment-delete-60')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('0 / 1')
    })

    it('shows the refusal of the API and keeps the attachment', async () => {
      const { wrapper, backend } = await openTask(withNotes())
      backend.failures['DELETE /api/attachments/60'] = { status: 409, error: 'The task "Task 7" is in an active sprint: it is locked.' }

      await click(wrapper, 'attachment-delete-60')
      await click(wrapper, 'confirm-dialog-confirm')

      expect(wrapper.text()).toContain('is in an active sprint: it is locked.')
      expect(attachmentNames(wrapper)).toEqual(['notes.txt'])
    })
  })

  describe('modification rules', () => {
    it.each([
      ['a task of the active sprint', { status: 'in_progress', actions: noActions({ statusTargets: ['todo', 'done'], block: true }) }],
      ['a task without the edit action', { actions: noActions() }],
    ])('offers no add, replace or delete on %s, but keeps the download links', async (_label, overrides) => {
      const { wrapper } = await openTask(taskDetail(7, { attachments: [attachment(60, 'notes.txt')], ...overrides }))

      expect(wrapper.get('[data-testid="task-detail-attachment-60"]').attributes('href')).toBe('/api/attachments/60')
      expect(wrapper.find('[data-testid="attachment-add-file"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="attachment-add"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="attachment-replace-file-60"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="attachment-replace-60"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="attachment-delete-60"]').exists()).toBe(false)
    })

    it('offers add, replace and delete when the task can be edited', async () => {
      const { wrapper } = await openTask(withNotes())

      expect(wrapper.find('[data-testid="attachment-add-file"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="attachment-add"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="attachment-replace-file-60"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="attachment-replace-60"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="attachment-delete-60"]').exists()).toBe(true)
    })
  })
})
