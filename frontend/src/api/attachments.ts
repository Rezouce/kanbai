import { consequencesOf } from '../components/confirm/sensitiveOperations'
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

/** Confirmation text for a file (single source: the "anonymization" sensitive operation). */
export function anonymizationMessage(fileName: string): string {
  return consequencesOf('anonymization', { fileName }).join(' ')
}

/** User-facing message (French) shown for a file whose confirmation was refused. */
export function anonymizationRefusedMessage(fileName: string): string {
  return `« ${fileName} » n'a pas été ajouté : anonymisation non confirmée.`
}

/** The user refused the confirmation for a file: nothing was sent. */
export class AnonymizationRefusedError extends Error {
  constructor(public readonly fileName: string) {
    super(anonymizationRefusedMessage(fileName))
    this.name = 'AnonymizationRefusedError'
  }
}

async function confirmAnonymization(confirm: AnonymizationConfirm, file: File): Promise<void> {
  if (!(await confirm(anonymizationMessage(file.name)))) {
    throw new AnonymizationRefusedError(file.name)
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
  await confirmAnonymization(options.confirm, file)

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
  await confirmAnonymization(options.confirm, file)

  const form = new FormData()
  form.append('file', file)
  form.append('anonymized', '1')

  return postFile(`/api/attachments/${id}/replace`, form, 'Attachment replacement')
}

/**
 * POST /api/tasks/{taskId}/attachments/discard (204, TASK 197): abandons the files uploaded by the
 * rich text editors and never saved. The backend deletes the unreferenced ones of the description /
 * dod contexts and ignores any other id.
 */
export async function discardTaskAttachments(taskId: number, attachmentIds: number[]): Promise<void> {
  const response = await apiFetch(`/api/tasks/${taskId}/attachments/discard`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ attachmentIds }),
  })
  if (!response.ok) {
    throw await failure(response, 'Attachment discard')
  }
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
