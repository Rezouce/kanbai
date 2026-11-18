import { apiFetch } from './http'

/**
 * Comments API client (TASK 030 API, TASK 088 interface).
 *
 * A non-2xx response rejects with an Error whose message is the API message ({"error"}) when
 * there is one. Uploads ask the anonymization confirmation BEFORE any request (see attachments.ts).
 */
import { anonymizationMessage, AnonymizationRefusedError, type AnonymizationConfirm, type Attachment } from './attachments'
import type { RichTextDocument, TaskComment } from './tasks'

async function failure(response: Response, action: string): Promise<Error> {
  let message = `${action} failed with HTTP ${response.status}`
  try {
    const body = (await response.json()) as { error?: unknown }
    if (typeof body?.error === 'string' && body.error !== '') {
      message = body.error
    }
  } catch {
    // Not JSON: keep the generic message.
  }
  return new Error(message)
}

async function sendContent(url: string, method: 'POST' | 'PATCH', content: RichTextDocument | null, action: string): Promise<TaskComment> {
  const response = await apiFetch(url, {
    method,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ content }),
  })
  if (!response.ok) {
    throw await failure(response, action)
  }
  return (await response.json()) as TaskComment
}

/** POST /api/tasks/{taskId}/comments. */
export function addComment(taskId: number, content: RichTextDocument | null): Promise<TaskComment> {
  return sendContent(`/api/tasks/${taskId}/comments`, 'POST', content, 'Comment creation')
}

/** PATCH /api/comments/{commentId} (author only). */
export function updateComment(commentId: number, content: RichTextDocument | null): Promise<TaskComment> {
  return sendContent(`/api/comments/${commentId}`, 'PATCH', content, 'Comment edition')
}

/** DELETE /api/comments/{commentId} (author only, 204): its images and attachments are deleted too. */
export async function deleteComment(commentId: number): Promise<void> {
  const response = await apiFetch(`/api/comments/${commentId}`, {
    method: 'DELETE',
    headers: { Accept: 'application/json' },
  })
  if (!response.ok) {
    throw await failure(response, 'Comment deletion')
  }
}

/** POST /api/comments/{commentId}/attachments, after the anonymization confirmation. */
export async function uploadCommentAttachment(
  commentId: number,
  file: File,
  options: { confirm: AnonymizationConfirm },
): Promise<Attachment> {
  if (!(await options.confirm(anonymizationMessage(file.name)))) {
    throw new AnonymizationRefusedError(file.name)
  }

  const form = new FormData()
  form.append('file', file)
  form.append('anonymized', '1')

  const response = await apiFetch(`/api/comments/${commentId}/attachments`, {
    method: 'POST',
    headers: { Accept: 'application/json' },
    body: form,
  })
  if (!response.ok) {
    throw await failure(response, 'Comment attachment upload')
  }
  return (await response.json()) as Attachment
}
