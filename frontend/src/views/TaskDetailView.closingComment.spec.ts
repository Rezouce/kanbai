import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { CAROL, installTaskBackend, taskDetail } from '../testing/fakeTaskBackend'
import { installCommentBackend } from '../testing/fakeCommentBackend'

/**
 * TASK 199 (Kanbai.md TASK 030 and TASK 054): a closing comment (written at the closing of a
 * sprint, `sprintOccurrence` not null in the detail JSON) can be neither edited nor deleted, even by
 * its author: the backend refuses (Comments::assertAuthor, ClosingCommentImmutableException). The
 * detail page therefore offers neither [data-testid="comment-edit-<id>"] nor
 * [data-testid="comment-delete-<id>"] on it, while the other comments of the same author keep both.
 */

type Doc = Record<string, unknown>

const ME = { id: 1, name: 'Bob', avatar: null }
const content = (value: string): Doc => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: value }] }] })
const OCCURRENCE = { id: 40, sprint: { id: 12, number: 3, name: 'Sprint 3' } }

function comment(id: number, author: typeof ME, text: string, sprintOccurrence: typeof OCCURRENCE | null = null): Doc {
  const createdAt = '2026-10-03T08:00:00.000+00:00'
  return { id, author, content: content(text), attachments: [], sprintOccurrence, createdAt, updatedAt: createdAt }
}

async function openTask(comments: Doc[]): Promise<VueWrapper> {
  installAccountBackend()
  const tasks = installTaskBackend({ details: { 7: taskDetail(7, { comments }) } })
  installCommentBackend(tasks.backend, { currentDeveloper: ME })
  const { wrapper } = await mountApp('/tasks/7')
  expect(wrapper.find('[data-testid="task-detail"]').exists()).toBe(true)
  return wrapper
}

describe('closing comments in the task detail page (TASK 199)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('offers neither Modifier nor Supprimer on a closing comment of the current developer', async () => {
    const wrapper = await openTask([comment(90, ME, 'Sprint closing note', OCCURRENCE), comment(91, ME, 'Ordinary note')])

    const closing = wrapper.get('[data-testid="task-detail-comment-90"]')
    expect(closing.text()).toContain('Sprint closing note')
    expect(wrapper.find('[data-testid="comment-edit-90"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="comment-delete-90"]').exists()).toBe(false)

    expect(wrapper.find('[data-testid="comment-edit-91"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="comment-delete-91"]').exists()).toBe(true)
  })

  it('still offers nothing on the comments of another developer', async () => {
    const wrapper = await openTask([comment(92, CAROL, 'From Carol')])

    expect(wrapper.find('[data-testid="comment-edit-92"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="comment-delete-92"]').exists()).toBe(false)
  })
})
