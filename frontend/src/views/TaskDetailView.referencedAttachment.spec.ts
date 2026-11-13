import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { installTaskBackend, noActions, taskDetail } from '../testing/fakeTaskBackend'
import { attachment, installAttachmentBackend, type FakeAttachmentBackend } from '../testing/fakeAttachmentBackend'

/**
 * TASK 114: an attachment still referenced by the description, the DoD or a comment cannot be
 * deleted. DELETE /api/attachments/{id} answers 409 {"error", "referencedBy"} (see
 * tests/Functional/TaskAttachments/ReferencedAttachmentApiTest.php) and changes nothing.
 *
 * In the task detail page (/tasks/:id):
 * - the message of the API is shown ([data-testid="confirmed-action-error"], role="alert");
 * - the list [data-testid="task-detail-attachments"] keeps every attachment (none disappears,
 *   the list is not emptied by the failure);
 * - the description and the approvals are shown unchanged;
 * - the message stays visible once the dialog is closed, and the other attachments can still
 *   be deleted.
 */

type Doc = Record<string, unknown>

const REFUSAL = 'The attachment "screen.png" is still referenced by the description: remove it from the content first.'

const description = {
  type: 'doc',
  content: [
    { type: 'paragraph', content: [{ type: 'text', text: 'See the screenshot' }] },
    { type: 'image', attrs: { attachmentId: 60, alt: 'screen', title: null } },
  ],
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
  return { wrapper, backend: attachments.backend }
}

const referenced = () =>
  taskDetail(7, {
    actions: noActions({ edit: true, attachments: true }),
    description,
    readyForWork: true,
    approvalCount: 1,
    requiredApprovals: 1,
    approvals: [{ id: 4, name: 'Dave', avatar: null }],
    attachments: [attachment(60, 'screen.png', { context: 'description', mimeType: 'image/png' }), attachment(61, 'notes.txt')],
  })

describe('deleting an attachment still referenced (TASK 114)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('shows the refusal of the API and keeps the whole list', async () => {
    const { wrapper, backend } = await openTask(referenced(), { resetApprovalsOnChange: true })
    backend.failures['DELETE /api/attachments/60'] = { status: 409, error: REFUSAL }

    await click(wrapper, 'attachment-delete-60')
    await click(wrapper, 'confirm-dialog-confirm')

    const alert = wrapper.get('[data-testid="confirmed-action-error"]')
    expect(alert.attributes('role')).toBe('alert')
    expect(alert.text()).toContain('still referenced by the description')
    expect(attachmentNames(wrapper)).toEqual(['screen.png', 'notes.txt'])
    expect(wrapper.get('[data-testid="task-detail-attachment-60"]').attributes('href')).toBe('/api/attachments/60')
    expect(wrapper.get('[data-testid="task-detail-description"]').text()).toContain('See the screenshot')
    expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('1 / 1')
    expect(wrapper.find('[data-testid="task-detail-approval-4"]').exists()).toBe(true)
  })

  it('keeps the message and the list once the dialog is closed', async () => {
    const { wrapper, backend } = await openTask(referenced())
    backend.failures['DELETE /api/attachments/60'] = { status: 409, error: REFUSAL }

    await click(wrapper, 'attachment-delete-60')
    await click(wrapper, 'confirm-dialog-confirm')
    await click(wrapper, 'confirm-dialog-cancel')

    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('still referenced by the description')
    expect(attachmentNames(wrapper)).toEqual(['screen.png', 'notes.txt'])
  })

  it('still deletes an attachment that is not referenced afterwards', async () => {
    const { wrapper, backend } = await openTask(referenced())
    backend.failures['DELETE /api/attachments/60'] = { status: 409, error: REFUSAL }

    await click(wrapper, 'attachment-delete-60')
    await click(wrapper, 'confirm-dialog-confirm')
    await click(wrapper, 'confirm-dialog-cancel')
    await click(wrapper, 'attachment-delete-61')
    await click(wrapper, 'confirm-dialog-confirm')

    expect(attachmentNames(wrapper)).toEqual(['screen.png'])
  })
})
