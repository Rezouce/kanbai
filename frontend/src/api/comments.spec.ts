import { afterEach, describe, expect, it, vi } from 'vitest'
import { addComment, deleteComment, updateComment, uploadCommentAttachment } from './comments'
import { AnonymizationRefusedError, anonymizationMessage } from './attachments'

/**
 * TASK 088: comments API client (frontend/src/api/comments.ts), on the API of TASK 030
 * (tests/Functional/Comments/CommentApiTest.php).
 *
 * - addComment(taskId, content): POST /api/tasks/{taskId}/comments, JSON {"content"} -> the
 *   comment JSON (TaskComment of api/tasks.ts).
 * - updateComment(commentId, content): PATCH /api/comments/{commentId}, JSON {"content"} -> the
 *   comment JSON.
 * - deleteComment(commentId): DELETE /api/comments/{commentId} (204, no body).
 * - uploadCommentAttachment(commentId, file, {confirm}): asks `confirm(anonymizationMessage(file.name))`
 *   BEFORE any request (refused -> AnonymizationRefusedError, nothing sent), then POST
 *   /api/comments/{commentId}/attachments, multipart FormData "file" + "anonymized=1", without a
 *   hand-written Content-Type -> the attachment JSON.
 * - A non-2xx response rejects with an Error whose message contains the API message ({"error"}).
 */

type Doc = Record<string, unknown>
const content: Doc = { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Hello' }] }] }

const commentJson = {
  id: 90,
  author: { id: 1, name: 'Bob', avatar: null },
  content,
  attachments: [],
  sprintOccurrence: null,
  createdAt: '2026-11-06T10:00:00.000+00:00',
  updatedAt: '2026-11-06T10:00:00.000+00:00',
}

const attachmentJson = {
  id: 800,
  originalName: 'screen.png',
  mimeType: 'image/png',
  size: 3,
  context: 'comment',
  uploadedBy: { id: 1, name: 'Bob', avatar: null },
  createdAt: '2026-11-06T10:00:00.000+00:00',
  url: '/api/attachments/800',
}

function mockFetch(status: number, body?: unknown) {
  const fetchMock = vi.fn(async () => ({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  }))
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function request(fetchMock: ReturnType<typeof mockFetch>, index = 0): { url: string; init: RequestInit } {
  const [url, init] = fetchMock.mock.calls[index] as unknown as [string, RequestInit | undefined]
  return { url, init: init ?? {} }
}

function headerOf(init: RequestInit, name: string): string | null {
  return new Headers(init.headers).get(name)
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('comments API client (TASK 088)', () => {
  it('adds a comment to a task', async () => {
    const fetchMock = mockFetch(201, commentJson)

    await expect(addComment(7, content)).resolves.toEqual(commentJson)

    const { url, init } = request(fetchMock)
    expect(url).toBe('/api/tasks/7/comments')
    expect(init.method).toBe('POST')
    expect(headerOf(init, 'Content-Type')).toContain('application/json')
    expect(JSON.parse(String(init.body))).toEqual({ content })
  })

  it('edits a comment', async () => {
    const fetchMock = mockFetch(200, commentJson)

    await expect(updateComment(90, content)).resolves.toEqual(commentJson)

    const { url, init } = request(fetchMock)
    expect(url).toBe('/api/comments/90')
    expect(init.method).toBe('PATCH')
    expect(JSON.parse(String(init.body))).toEqual({ content })
  })

  it('deletes a comment', async () => {
    const fetchMock = mockFetch(204)

    await expect(deleteComment(90)).resolves.toBeUndefined()

    const { url, init } = request(fetchMock)
    expect(url).toBe('/api/comments/90')
    expect(init.method).toBe('DELETE')
  })

  it('uploads an attachment to a comment after the anonymization confirmation', async () => {
    const fetchMock = mockFetch(201, attachmentJson)
    const confirm = vi.fn().mockReturnValue(true)
    const file = new File(['png'], 'screen.png', { type: 'image/png' })

    await expect(uploadCommentAttachment(90, file, { confirm })).resolves.toEqual(attachmentJson)

    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('screen.png'))
    const { url, init } = request(fetchMock)
    expect(url).toBe('/api/comments/90/attachments')
    expect(init.method).toBe('POST')
    expect(init.body).toBeInstanceOf(FormData)
    const form = init.body as FormData
    expect((form.get('file') as File).name).toBe('screen.png')
    expect(form.get('anonymized')).toBe('1')
    expect(headerOf(init, 'Content-Type')).toBeNull()
  })

  it('sends nothing when the anonymization is not confirmed', async () => {
    const fetchMock = mockFetch(201, attachmentJson)

    await expect(
      uploadCommentAttachment(90, new File(['png'], 'screen.png', { type: 'image/png' }), { confirm: async () => false }),
    ).rejects.toBeInstanceOf(AnonymizationRefusedError)

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it.each([
    ['addComment', () => addComment(7, content), 422, 'The comment content is required (a rich text document).'],
    ['updateComment', () => updateComment(90, content), 403, 'Only the author of a comment may change it.'],
    ['deleteComment', () => deleteComment(90), 403, 'Only the author of a comment may change it.'],
    [
      'uploadCommentAttachment',
      () => uploadCommentAttachment(90, new File(['x'], 'x.txt'), { confirm: () => true }),
      403,
      'Only the author of a comment may change it.',
    ],
  ])('%s rejects with the API message', async (_name, call, status, error) => {
    mockFetch(status, { error })

    await expect(call()).rejects.toThrow(error)
  })
})
