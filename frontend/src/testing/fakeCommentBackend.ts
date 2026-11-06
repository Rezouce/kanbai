import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'
import type { FakeTaskBackend } from './fakeTaskBackend'

/**
 * Fake comments API (TASK 030 contract, see tests/Functional/Comments/CommentApiTest.php),
 * installed on top of the current global fetch (install the account and task backends first):
 * comment requests are answered here, any other request is passed to the previous fetch. The
 * comments live in the task details of the task backend (`details[taskId].comments`), so a reload
 * of GET /api/tasks/{id} shows the changes.
 *
 * - GET  /api/tasks/{id}/comments          -> 200 the comments of the task;
 * - POST /api/tasks/{id}/comments          -> 201 the comment (author = current developer);
 *                                             422 {"error"} for a missing / empty content;
 * - PATCH /api/comments/{id}               -> 200 the comment; 403 not the author; 422 empty;
 * - DELETE /api/comments/{id}              -> 204; 403 not the author;
 * - POST /api/comments/{id}/attachments    -> 201 the attachment (multipart "file" +
 *                                             "anonymized=1"); 403 not the author; 422 otherwise.
 * `failures` forces the answer of the next matching request ("METHOD /path" -> status + error).
 * Bodies are recorded: parsed JSON for a string body, the FormData itself otherwise.
 */

type Json = Record<string, unknown>

export interface CommentAuthor {
  id: number
  name: string
  avatar: string | null
}

export interface FakeCommentBackend {
  currentDeveloper: CommentAuthor
  /** Forced answers, consumed once: key "POST /api/tasks/7/comments", "PATCH /api/comments/90"... */
  failures: Record<string, { status: number; error: string }>
  nextCommentId: number
  nextAttachmentId: number
  now: string
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

function isEmptyContent(content: unknown): boolean {
  if (content === null || typeof content !== 'object') {
    return true
  }
  const visit = (node: Json): boolean => {
    if (node.type === 'image' || node.type === 'attachment') {
      return true
    }
    if (node.type === 'text' && typeof node.text === 'string' && node.text.trim() !== '') {
      return true
    }
    return Array.isArray(node.content) && (node.content as Json[]).some(visit)
  }
  return !visit(content as Json)
}

/** Installs the fake comments API on top of the current global fetch. */
export function installCommentBackend(
  tasks: FakeTaskBackend,
  overrides: Partial<FakeCommentBackend> = {},
): { backend: FakeCommentBackend; calls: RecordedCall[] } {
  const backend: FakeCommentBackend = {
    currentDeveloper: { id: 1, name: 'Bob', avatar: null },
    failures: {},
    nextCommentId: 500,
    nextAttachmentId: 800,
    now: '2026-11-06T10:00:00.000+00:00',
    ...overrides,
  }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch

  const commentsOf = (taskId: number): Json[] | undefined => tasks.details[taskId]?.comments as Json[] | undefined

  // Copy on write: the task backend hands its detail objects to the app, which must never see the
  // backend change them behind its back.
  const copy = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T
  const setComments = (taskId: number, list: Json[]): void => {
    tasks.details[taskId] = { ...tasks.details[taskId], comments: list }
  }

  function findComment(id: number): { taskId: number; comment: Json; list: Json[] } | null {
    for (const [taskId, detail] of Object.entries(tasks.details)) {
      const list = (detail.comments as Json[] | undefined) ?? []
      const comment = list.find((candidate) => candidate.id === id)
      if (comment) {
        return { taskId: Number(taskId), comment, list }
      }
    }
    return null
  }

  const replaceComment = (found: { taskId: number; comment: Json; list: Json[] }, next: Json | null): void => {
    setComments(
      found.taskId,
      next === null ? found.list.filter((c) => c !== found.comment) : found.list.map((c) => (c === found.comment ? next : c)),
    )
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      const taskComments = /^\/api\/tasks\/(\d+)\/comments$/.exec(path)
      const comment = /^\/api\/comments\/(\d+)$/.exec(path)
      const commentAttachments = /^\/api\/comments\/(\d+)\/attachments$/.exec(path)
      if (taskComments === null && comment === null && commentAttachments === null) {
        return previous(input, init)
      }

      const body =
        typeof init?.body === 'string' ? (init.body === '' ? undefined : JSON.parse(init.body)) : (init?.body ?? undefined)
      calls.push({ method, url, body })

      const forced = backend.failures[`${method} ${path}`]
      if (forced !== undefined) {
        delete backend.failures[`${method} ${path}`]
        return jsonResponse(forced.status, { error: forced.error })
      }

      if (taskComments !== null) {
        const list = commentsOf(Number(taskComments[1]))
        if (list === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        if (method === 'GET') {
          return jsonResponse(200, copy(list))
        }
        if (method !== 'POST') {
          return jsonResponse(405, { error: 'Method not allowed.' })
        }
        const content = (body as Json | undefined)?.content
        if (isEmptyContent(content)) {
          return jsonResponse(422, { error: 'The comment content is required (a rich text document).' })
        }
        const created: Json = {
          id: backend.nextCommentId++,
          author: backend.currentDeveloper,
          content,
          attachments: [],
          sprintOccurrence: null,
          createdAt: backend.now,
          updatedAt: backend.now,
        }
        setComments(Number(taskComments[1]), [...list, created])
        return jsonResponse(201, copy(created))
      }

      const id = Number((comment ?? commentAttachments)![1])
      const found = findComment(id)
      if (found === null) {
        return jsonResponse(404, { error: 'Comment not found.' })
      }
      if ((found.comment.author as CommentAuthor).id !== backend.currentDeveloper.id) {
        return jsonResponse(403, { error: 'Only the author of a comment may change it.' })
      }

      if (commentAttachments !== null) {
        if (method !== 'POST') {
          return jsonResponse(405, { error: 'Method not allowed.' })
        }
        const form = body instanceof FormData ? body : null
        const file = form?.get('file')
        if (form === null || !(file instanceof Blob)) {
          return jsonResponse(422, { error: 'A file is required (multipart field "file").' })
        }
        if (form.get('anonymized') !== '1') {
          return jsonResponse(422, { error: 'The anonymization of the file must be confirmed.' })
        }
        const attachmentId = backend.nextAttachmentId++
        const attachment: Json = {
          id: attachmentId,
          originalName: file instanceof File ? file.name : 'file',
          mimeType: file.type || 'application/octet-stream',
          size: file.size,
          context: 'comment',
          uploadedBy: backend.currentDeveloper,
          createdAt: backend.now,
          url: `/api/attachments/${attachmentId}`,
        }
        replaceComment(found, { ...found.comment, attachments: [...(found.comment.attachments as Json[]), attachment] })
        return jsonResponse(201, copy(attachment))
      }

      if (method === 'PATCH') {
        const content = (body as Json | undefined)?.content
        if (isEmptyContent(content)) {
          return jsonResponse(422, { error: 'The comment content is required (a rich text document).' })
        }
        const updated = { ...found.comment, content, updatedAt: backend.now }
        replaceComment(found, updated)
        return jsonResponse(200, copy(updated))
      }
      if (method === 'DELETE') {
        replaceComment(found, null)
        return jsonResponse(204)
      }

      return jsonResponse(405, { error: 'Method not allowed.' })
    }),
  )

  return { backend, calls }
}
