import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import TaskContentEditor from './TaskContentEditor.vue'

/**
 * TASK 197: « Annuler » in the task editor leaves no orphan file.
 *
 * The files uploaded from the description / DoD editors during the editing session (POST
 * /api/tasks/{id}/attachments, context description / dod) are not saved in the content until
 * « Enregistrer ». On [data-testid="task-edit-cancel"], the editor emits `cancel` and discards
 * them with ONE request POST /api/tasks/{id}/attachments/discard {"attachmentIds": [ids]} (ids
 * in upload order; the backend ignores any id still referenced). No PATCH is sent. A cancel
 * without any upload sends nothing (TASK 086). A failure of the discard request does not
 * prevent the cancel.
 */

const task = () => ({
  id: 7,
  title: 'Fix login',
  description: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Context' }] }] },
  dod: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Login works' }] }] },
  project: { id: 3, name: 'Kanbai project' },
  team: { id: 4, name: 'Core team' },
  type: { id: 5, name: 'Feature' },
  storyPoints: 5,
  version: 3,
  status: 'todo',
  backlogPosition: 0,
  blocked: false,
  readyForWork: false,
  approvalCount: 0,
  requiredApprovals: 2,
  creator: { id: 1, name: 'Alice', avatar: null },
  assignees: [],
  createdAt: '2026-10-01T08:00:00.000+00:00',
  updatedAt: '2026-10-02T08:00:00.000+00:00',
})

/** Upload -> 201 with ids 55, 56, ...; discard -> `discardStatus`; anything else -> 200 []. */
function mockApi(discardStatus = 204) {
  let nextId = 55
  const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
    const method = (init?.method ?? 'GET').toUpperCase()
    if (method === 'POST' && url.endsWith('/attachments')) {
      const form = init?.body as FormData
      const id = nextId++
      return {
        ok: true,
        status: 201,
        json: async () => ({
          id,
          originalName: (form.get('file') as File).name,
          mimeType: 'image/png',
          size: 3,
          context: String(form.get('context')),
          uploadedBy: { id: 1, name: 'Alice', avatar: null },
          createdAt: '2026-11-18T10:00:00+00:00',
          url: `/api/attachments/${id}`,
        }),
      }
    }
    if (url.endsWith('/attachments/discard')) {
      return { ok: discardStatus < 300, status: discardStatus, json: async () => (discardStatus < 300 ? undefined : { error: 'Boom' }) }
    }
    return { ok: true, status: 200, json: async () => [] }
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

const mounted: VueWrapper[] = []

async function mountEditor(): Promise<VueWrapper> {
  const wrapper = mount(TaskContentEditor, {
    props: { task: task(), confirmAnonymization: () => true } as never,
  }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  await nextTick()
  return wrapper
}

async function upload(wrapper: VueWrapper, section: 'task-edit-description' | 'task-edit-dod', name: string): Promise<void> {
  const input = wrapper.get(`[data-testid="${section}"] [data-testid="rt-image-input"]`)
  Object.defineProperty(input.element, 'files', { value: [new File(['png'], name, { type: 'image/png' })], configurable: true })
  await input.trigger('change')
  for (let i = 0; i < 3; i++) {
    await flushPromises()
    await nextTick()
  }
}

async function cancel(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="task-edit-cancel"]').trigger('click')
  await flushPromises()
  await nextTick()
}

function discardCalls(fetchMock: ReturnType<typeof mockApi>): { url: string; init: RequestInit }[] {
  return fetchMock.mock.calls
    .filter(([url]) => String(url).endsWith('/attachments/discard'))
    .map(([url, init]) => ({ url: String(url), init: init as RequestInit }))
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()?.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TaskContentEditor (TASK 197): cancelling discards the files uploaded during the edition', () => {
  it('deletes the image uploaded in the description when « Annuler » is clicked', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()
    await upload(wrapper, 'task-edit-description', 'screen.png')

    await cancel(wrapper)

    expect(wrapper.emitted('cancel')).toHaveLength(1)
    const calls = discardCalls(fetchMock)
    expect(calls).toHaveLength(1)
    expect(calls[0].url).toBe('/api/tasks/7/attachments/discard')
    expect(calls[0].init.method).toBe('POST')
    expect(JSON.parse(String(calls[0].init.body))).toEqual({ attachmentIds: [55] })
    expect(fetchMock.mock.calls.some(([, init]) => (init as RequestInit | undefined)?.method === 'PATCH')).toBe(false)
  })

  it('discards every file uploaded in the description and the DoD in one request', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()
    await upload(wrapper, 'task-edit-description', 'screen.png')
    await upload(wrapper, 'task-edit-dod', 'expected.png')

    await cancel(wrapper)

    const calls = discardCalls(fetchMock)
    expect(calls).toHaveLength(1)
    expect(JSON.parse(String(calls[0].init.body))).toEqual({ attachmentIds: [55, 56] })
  })

  it('sends no discard request when nothing was uploaded', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await cancel(wrapper)

    expect(wrapper.emitted('cancel')).toHaveLength(1)
    expect(discardCalls(fetchMock)).toEqual([])
  })

  it('still cancels when the discard request fails', async () => {
    mockApi(500)
    const wrapper = await mountEditor()
    await upload(wrapper, 'task-edit-description', 'screen.png')

    await cancel(wrapper)

    expect(wrapper.emitted('cancel')).toHaveLength(1)
  })
})
