import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  AnonymizationRefusedError,
  anonymizationMessage,
  anonymizationRefusedMessage,
  deleteAttachment,
  replaceAttachment,
  uploadTaskAttachment,
} from './attachments'

/**
 * TASK 029: task attachments API client (frontend/src/api/attachments.ts).
 *
 * - uploadTaskAttachment(taskId, file, { context?, confirm }) asks `confirm` (sync or async)
 *   to confirm that the content is anonymized BEFORE any request. A negative answer rejects
 *   with AnonymizationRefusedError and sends nothing. Otherwise POST multipart (FormData:
 *   file, anonymized = '1', context, default 'task') to /api/tasks/{taskId}/attachments,
 *   without a hand-written Content-Type header (the browser sets the multipart boundary);
 *   resolves with the parsed JSON, rejects on a non-2xx status.
 * - replaceAttachment(id, file, { confirm }): same confirmation rule, POST multipart
 *   (file, anonymized = '1') to /api/attachments/{id}/replace.
 * - deleteAttachment(id): DELETE /api/attachments/{id}, resolves (void) on 204 without
 *   reading a body, rejects on a non-2xx status.
 *
 * TASK 198: the confirmation is in French and names the file, defined once:
 * anonymizationMessage(fileName) is consequencesOf('anonymization', { fileName }) joined by a
 * space. A refusal rejects with AnonymizationRefusedError(fileName), whose message is
 * anonymizationRefusedMessage(fileName) (« x » n'a pas été ajouté : anonymisation non confirmée).
 */

const attachmentJson = {
  id: 12,
  originalName: 'notes.txt',
  mimeType: 'text/plain',
  size: 5,
  context: 'task',
  uploadedBy: { id: 1, name: 'Alice', avatar: null },
  createdAt: '2026-11-03T10:00:00+00:00',
  url: '/api/attachments/12',
}

function mockFetch(status: number, body: unknown) {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function mockFetchNoContent() {
  const fetchMock = vi.fn().mockResolvedValue({
    ok: true,
    status: 204,
    json: async () => {
      throw new SyntaxError('Unexpected end of JSON input')
    },
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function aFile(name = 'notes.txt', content = 'hello'): File {
  return new File([content], name, { type: 'text/plain' })
}

function sentRequest(fetchMock: ReturnType<typeof vi.fn>): { url: string; init: RequestInit } {
  expect(fetchMock).toHaveBeenCalledTimes(1)
  const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
  return { url, init }
}

function sentForm(init: RequestInit): FormData {
  expect(init.body).toBeInstanceOf(FormData)
  return init.body as FormData
}

describe('uploadTaskAttachment', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('asks to confirm that the content is anonymized before uploading', async () => {
    mockFetch(201, attachmentJson)
    const confirm = vi.fn().mockReturnValue(true)

    await uploadTaskAttachment(7, aFile(), { confirm })

    expect(confirm).toHaveBeenCalledTimes(1)
    const message = confirm.mock.calls[0][0]
    expect(typeof message).toBe('string')
    expect(message).toMatch(/anonymi/i)
  })

  it('asks the confirmation in French, naming the file (TASK 198)', async () => {
    mockFetch(201, attachmentJson)
    const confirm = vi.fn().mockReturnValue(true)

    await uploadTaskAttachment(7, aFile('rapport.pdf'), { confirm })

    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('rapport.pdf'))
    expect(confirm.mock.calls[0][0]).toBe(
      "Le contenu de « rapport.pdf » est-il anonymisé ? Kanbai n'anonymise rien automatiquement.",
    )
  })

  it('rejects a refusal with a French error naming the file (TASK 198)', async () => {
    mockFetch(201, attachmentJson)

    const promise = uploadTaskAttachment(7, aFile('rapport.pdf'), { confirm: () => false })

    await expect(promise).rejects.toBeInstanceOf(AnonymizationRefusedError)
    await expect(promise).rejects.toThrow("« rapport.pdf » n'a pas été ajouté : anonymisation non confirmée.")
  })

  it('posts the file as multipart with the anonymization flag and returns the attachment', async () => {
    const fetchMock = mockFetch(201, attachmentJson)
    const file = aFile('notes.txt')

    const result = await uploadTaskAttachment(7, file, { context: 'description', confirm: () => true })

    const { url, init } = sentRequest(fetchMock)
    expect(url).toBe('/api/tasks/7/attachments')
    expect(init.method).toBe('POST')
    const form = sentForm(init)
    const sentFile = form.get('file')
    expect(sentFile).toBeInstanceOf(File)
    expect((sentFile as File).name).toBe('notes.txt')
    expect(form.get('anonymized')).toBe('1')
    expect(form.get('context')).toBe('description')
    expect(new Headers(init.headers).has('Content-Type')).toBe(false)
    expect(result).toEqual(attachmentJson)
  })

  it('uses the "task" context by default', async () => {
    const fetchMock = mockFetch(201, attachmentJson)

    await uploadTaskAttachment(7, aFile(), { confirm: () => true })

    const { init } = sentRequest(fetchMock)
    expect(sentForm(init).get('context')).toBe('task')
  })

  it('accepts an asynchronous confirmation', async () => {
    const fetchMock = mockFetch(201, attachmentJson)

    const result = await uploadTaskAttachment(7, aFile(), { context: 'dod', confirm: async () => true })

    const { init } = sentRequest(fetchMock)
    expect(sentForm(init).get('context')).toBe('dod')
    expect(result).toEqual(attachmentJson)
  })

  it('refuses the upload when the user does not confirm the anonymization', async () => {
    const fetchMock = mockFetch(201, attachmentJson)

    await expect(uploadTaskAttachment(7, aFile(), { confirm: () => false })).rejects.toBeInstanceOf(
      AnonymizationRefusedError,
    )

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('refuses the upload when the asynchronous confirmation is negative', async () => {
    const fetchMock = mockFetch(201, attachmentJson)

    await expect(uploadTaskAttachment(7, aFile(), { confirm: async () => false })).rejects.toBeInstanceOf(
      AnonymizationRefusedError,
    )

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('throws when the response is not successful', async () => {
    mockFetch(422, { error: 'Invalid upload.' })

    const promise = uploadTaskAttachment(7, aFile(), { confirm: () => true })

    await expect(promise).rejects.toThrow()
    await expect(promise).rejects.not.toBeInstanceOf(AnonymizationRefusedError)
  })
})

describe('AnonymizationRefusedError', () => {
  it('is an Error', () => {
    expect(new AnonymizationRefusedError('rapport.pdf')).toBeInstanceOf(Error)
  })

  it('names the refused file in French (TASK 198)', () => {
    const error = new AnonymizationRefusedError('rapport.pdf')

    expect(error.fileName).toBe('rapport.pdf')
    expect(error.message).toBe(anonymizationRefusedMessage('rapport.pdf'))
    expect(anonymizationRefusedMessage('rapport.pdf')).toBe("« rapport.pdf » n'a pas été ajouté : anonymisation non confirmée.")
  })
})

describe('replaceAttachment', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('asks to confirm the anonymization, then posts the new file to the replace endpoint', async () => {
    const replaced = { ...attachmentJson, id: 13, originalName: 'v2.txt', url: '/api/attachments/13' }
    const fetchMock = mockFetch(200, replaced)
    const confirm = vi.fn().mockResolvedValue(true)

    const result = await replaceAttachment(12, aFile('v2.txt'), { confirm })

    expect(confirm).toHaveBeenCalledTimes(1)
    expect(confirm).toHaveBeenCalledWith(anonymizationMessage('v2.txt'))
    const { url, init } = sentRequest(fetchMock)
    expect(url).toBe('/api/attachments/12/replace')
    expect(init.method).toBe('POST')
    const form = sentForm(init)
    expect((form.get('file') as File).name).toBe('v2.txt')
    expect(form.get('anonymized')).toBe('1')
    expect(new Headers(init.headers).has('Content-Type')).toBe(false)
    expect(result).toEqual(replaced)
  })

  it('refuses the replacement when the user does not confirm the anonymization', async () => {
    const fetchMock = mockFetch(200, attachmentJson)

    await expect(replaceAttachment(12, aFile(), { confirm: () => false })).rejects.toBeInstanceOf(
      AnonymizationRefusedError,
    )

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('throws when the response is not successful', async () => {
    mockFetch(409, { error: 'Edit the comment instead.' })

    await expect(replaceAttachment(12, aFile(), { confirm: () => true })).rejects.toThrow()
  })
})

describe('deleteAttachment', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends DELETE /api/attachments/{id} and resolves on 204', async () => {
    const fetchMock = mockFetchNoContent()

    await expect(deleteAttachment(12)).resolves.toBeUndefined()

    const { url, init } = sentRequest(fetchMock)
    expect(url).toBe('/api/attachments/12')
    expect(init.method).toBe('DELETE')
  })

  it('throws when the response is not successful', async () => {
    mockFetch(409, { error: 'Delete or edit the comment.' })

    await expect(deleteAttachment(12)).rejects.toThrow()
  })
})
