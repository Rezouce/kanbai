import { vi } from 'vitest'
import type { RecordedCall } from './fakeAccountBackend'
import type { FakeTaskBackend } from './fakeTaskBackend'

/**
 * Fake direct attachments API (TASK 029 / 087 contract, see
 * tests/Functional/TaskAttachments/TaskAttachmentsApiTest.php), installed on top of the current
 * global fetch (install the account and task backends first): attachment requests are answered
 * here, any other request is passed to the previous fetch. The attachments live in the task
 * details of the task backend (`details[taskId].attachments`), so a reload of GET /api/tasks/{id}
 * shows the changes.
 *
 * - POST   /api/tasks/{id}/attachments    -> 201 the attachment (multipart "file" + "anonymized=1",
 *                                           optional "context", default "task"); 422 otherwise;
 * - POST   /api/attachments/{id}/replace  -> 200 the NEW attachment (new id, same context), which
 *                                           takes the place of the old one in the list;
 * - DELETE /api/attachments/{id}          -> 204.
 * `failures` forces the answer of the next matching request ("METHOD /path" -> status + error).
 * `resetApprovalsOnChange` empties the approvals of the task on a delete or a replacement (the
 * backend rule for a Ready for work task in the backlog); an upload never touches them.
 * Bodies are recorded: the FormData itself.
 */

type Json = Record<string, unknown>

export interface FakeAttachmentBackend {
  uploader: { id: number; name: string; avatar: string | null }
  failures: Record<string, { status: number; error: string }>
  nextAttachmentId: number
  now: string
  resetApprovalsOnChange: boolean
}

function jsonResponse(status: number, body?: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => (body === undefined ? '' : JSON.stringify(body)),
  } as unknown as Response
}

export function attachment(id: number, originalName: string, overrides: Json = {}): Json {
  return {
    id,
    originalName,
    mimeType: 'text/plain',
    size: 12,
    context: 'task',
    uploadedBy: { id: 3, name: 'Carol', avatar: null },
    createdAt: '2026-10-03T08:00:00.000+00:00',
    url: `/api/attachments/${id}`,
    ...overrides,
  }
}

export function installAttachmentBackend(
  tasks: FakeTaskBackend,
  overrides: Partial<FakeAttachmentBackend> = {},
): { backend: FakeAttachmentBackend; calls: RecordedCall[] } {
  const backend: FakeAttachmentBackend = {
    uploader: { id: 1, name: 'Bob', avatar: null },
    failures: {},
    nextAttachmentId: 900,
    now: '2026-11-06T10:00:00.000+00:00',
    resetApprovalsOnChange: false,
    ...overrides,
  }
  const calls: RecordedCall[] = []
  const previous = globalThis.fetch as typeof fetch
  const copy = <T>(value: T): T => JSON.parse(JSON.stringify(value)) as T

  function setAttachments(taskId: number, list: Json[], resetApprovals: boolean): void {
    const detail: Json = { ...tasks.details[taskId], attachments: list }
    if (resetApprovals && backend.resetApprovalsOnChange) {
      detail.approvals = []
      detail.approvalCount = 0
    }
    detail.updatedAt = backend.now
    tasks.details[taskId] = detail
  }

  function findAttachment(id: number): { taskId: number; list: Json[]; found: Json } | null {
    for (const [taskId, detail] of Object.entries(tasks.details)) {
      const list = (detail.attachments as Json[] | undefined) ?? []
      const found = list.find((candidate) => candidate.id === id)
      if (found) {
        return { taskId: Number(taskId), list, found }
      }
    }
    return null
  }

  function created(file: File, context: string): Json {
    const id = backend.nextAttachmentId++
    return {
      id,
      originalName: file.name,
      mimeType: file.type || 'application/octet-stream',
      size: file.size,
      context,
      uploadedBy: backend.uploader,
      createdAt: backend.now,
      url: `/api/attachments/${id}`,
    }
  }

  function readForm(body: unknown): { file: File } | { error: Response } {
    const form = body instanceof FormData ? body : null
    const file = form?.get('file')
    if (form === null || !(file instanceof File)) {
      return { error: jsonResponse(422, { error: 'A file is required (multipart field "file").' }) }
    }
    if (form.get('anonymized') !== '1' && form.get('anonymized') !== 'true') {
      return { error: jsonResponse(422, { error: 'The anonymization of the file must be confirmed.' }) }
    }
    return { file }
  }

  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.pathname + input.search : input.url
      const path = url.split('?')[0]
      const method = (init?.method ?? 'GET').toUpperCase()
      const upload = /^\/api\/tasks\/(\d+)\/attachments$/.exec(path)
      const replace = /^\/api\/attachments\/(\d+)\/replace$/.exec(path)
      const single = /^\/api\/attachments\/(\d+)$/.exec(path)
      const handled = (upload !== null && method === 'POST') || (replace !== null && method === 'POST') || (single !== null && method === 'DELETE')
      if (!handled) {
        return previous(input, init)
      }

      const body = init?.body ?? undefined
      calls.push({ method, url, body })

      const forced = backend.failures[`${method} ${path}`]
      if (forced !== undefined) {
        delete backend.failures[`${method} ${path}`]
        return jsonResponse(forced.status, { error: forced.error })
      }

      if (upload !== null) {
        const taskId = Number(upload[1])
        if (tasks.details[taskId] === undefined) {
          return jsonResponse(404, { error: 'Task not found.' })
        }
        const form = readForm(body)
        if ('error' in form) {
          return form.error
        }
        const context = String((body as FormData).get('context') ?? 'task')
        const attachmentJson = created(form.file, context)
        setAttachments(taskId, [...((tasks.details[taskId].attachments as Json[]) ?? []), attachmentJson], false)
        return jsonResponse(201, copy(attachmentJson))
      }

      const id = Number((replace ?? single)![1])
      const target = findAttachment(id)
      if (target === null) {
        return jsonResponse(404, { error: 'Attachment not found.' })
      }

      if (replace !== null) {
        const form = readForm(body)
        if ('error' in form) {
          return form.error
        }
        const replacement = created(form.file, String(target.found.context))
        setAttachments(
          target.taskId,
          target.list.map((candidate) => (candidate === target.found ? replacement : candidate)),
          true,
        )
        return jsonResponse(200, copy(replacement))
      }

      setAttachments(
        target.taskId,
        target.list.filter((candidate) => candidate !== target.found),
        true,
      )
      return jsonResponse(204)
    }),
  )

  return { backend, calls }
}
