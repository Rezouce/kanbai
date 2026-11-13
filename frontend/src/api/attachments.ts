import { apiFetch } from './http'

/**
 * Task attachments API client (TASK 029), see "Attachments" in docs/architecture.md.
 *
 * Every new file (upload or replacement) requires the user to confirm that its content is
 * anonymized: `confirm` is asked BEFORE any request, a negative answer rejects with
 * AnonymizationRefusedError and sends nothing. Requests are multipart (FormData) without a
 * hand-written Content-Type header, so the browser sets the multipart boundary.
 */

export type AttachmentContext = 'task' | 'description' | 'dod' | 'comment'

/** Contexts of the attachments added directly to a task (comment ones go through comments). */
export type TaskAttachmentContext = Exclude<AttachmentContext, 'comment'>

export interface Attachment {
  id: number
  originalName: string
  /** Detected from the content. */
  mimeType: string
  /** Bytes. */
  size: number
  context: AttachmentContext
  uploadedBy: { id: number; name: string; avatar: string | null }
  /** ISO 8601, UTC. */
  createdAt: string
  /** Download URL (/api/attachments/{id}). */
  url: string
}

/** Asks the user to confirm the anonymization; may be asynchronous (e.g. a dialog). */
export type AnonymizationConfirm = (message: string) => boolean | Promise<boolean>

export const ANONYMIZATION_MESSAGE =
  'Confirm that the content of this file is anonymized (no personal or confidential data). ' +
  'Kanbai does not anonymize anything automatically.'

/** The user did not confirm that the content is anonymized: nothing was sent. */
export class AnonymizationRefusedError extends Error {
  constructor(message = 'The file was not added: its anonymization was not confirmed.') {
    super(message)
    this.name = 'AnonymizationRefusedError'
  }
}

async function confirmAnonymization(confirm: AnonymizationConfirm): Promise<void> {
  if (!(await confirm(ANONYMIZATION_MESSAGE))) {
    throw new AnonymizationRefusedError()
  }
}

async function failure(response: Response, action: string): Promise<Error> {
  let detail = ''
  try {
    const body = (await response.json()) as { error?: unknown }
    if (typeof body?.error === 'string') {
      detail = `: ${body.error}`
    }
  } catch {
    // No JSON body.
  }
  return new Error(`${action} failed with HTTP ${response.status}${detail}`)
}

async function postFile(url: string, form: FormData, action: string): Promise<Attachment> {
  const response = await apiFetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json' },
    body: form,
  })
  if (!response.ok) {
    throw await failure(response, action)
  }
  return (await response.json()) as Attachment
}

/**
 * POST /api/tasks/{taskId}/attachments, after the anonymization confirmation.
 */
export async function uploadTaskAttachment(
  taskId: number,
  file: File,
  options: { context?: TaskAttachmentContext; confirm: AnonymizationConfirm },
): Promise<Attachment> {
  await confirmAnonymization(options.confirm)

  const form = new FormData()
  form.append('file', file)
  form.append('anonymized', '1')
  form.append('context', options.context ?? 'task')

  return postFile(`/api/tasks/${taskId}/attachments`, form, 'Attachment upload')
}

/**
 * POST /api/attachments/{id}/replace, after the anonymization confirmation: resolves with
 * the NEW attachment (new id, same task and context).
 */
export async function replaceAttachment(
  id: number,
  file: File,
  options: { confirm: AnonymizationConfirm },
): Promise<Attachment> {
  await confirmAnonymization(options.confirm)

  const form = new FormData()
  form.append('file', file)
  form.append('anonymized', '1')

  return postFile(`/api/attachments/${id}/replace`, form, 'Attachment replacement')
}

/**
 * DELETE /api/attachments/{id} (204, no body). Comment attachments are refused (409).
 */
export async function deleteAttachment(id: number): Promise<void> {
  const response = await apiFetch(`/api/attachments/${id}`, {
    method: 'DELETE',
    headers: { Accept: 'application/json' },
  })
  if (!response.ok) {
    throw await failure(response, 'Attachment deletion')
  }
}
