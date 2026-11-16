import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import TaskContentEditor from './TaskContentEditor.vue'

/**
 * TASK 110: TaskContentEditor also edits the title and the story points (the description and the
 * DoD are covered by TaskContentEditor.spec.ts, TASK 086).
 *
 * - input[data-testid="task-edit-title"]: the title, prefilled with task.title;
 * - input[data-testid="task-edit-story-points"]: the story points, prefilled with task.storyPoints
 *   (empty for null);
 * - task-edit-save: ONE PATCH /api/tasks/{id} with the loaded `version` and only the changed fields
 *   among title, description, dod, storyPoints (a number, null when the field is empty; TASK 153),
 *   then `saved` with the returned task;
 * - a refusal: the API message in task-edit-error ([role="alert"]), no `saved`, the fields keep
 *   what was typed.
 */

const doc = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

const task = (overrides: Record<string, unknown> = {}) => ({
  id: 7,
  title: 'Fix login',
  description: doc('Users cannot log in'),
  dod: doc('Login works'),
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
  ...overrides,
})

const mounted: VueWrapper[] = []

async function mountEditor(overrides: Record<string, unknown> = {}): Promise<VueWrapper> {
  const wrapper = mount(TaskContentEditor, { props: { task: task(overrides) } as never, attachTo: document.body }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  await nextTick()
  return wrapper
}

function mockApi(status = 200, error?: string) {
  const fetchMock = vi.fn(async (_url: string, init?: RequestInit) => {
    const sent = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>
    return {
      ok: status >= 200 && status < 300,
      status,
      json: async () => (error === undefined ? task(sent) : { error }),
    }
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function patchBody(fetchMock: ReturnType<typeof mockApi>): Record<string, unknown> {
  const patches = fetchMock.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method === 'PATCH')
  expect(patches).toHaveLength(1)
  expect(patches[0][0]).toBe('/api/tasks/7')
  return JSON.parse(String((patches[0][1] as RequestInit).body)) as Record<string, unknown>
}

async function save(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="task-edit-save"]').trigger('click')
  await flushPromises()
}

function value(wrapper: VueWrapper, testId: string): string {
  return (wrapper.get(`[data-testid="${testId}"]`).element as HTMLInputElement).value
}

afterEach(() => {
  while (mounted.length > 0) {
    mounted.pop()?.unmount()
  }
  vi.unstubAllGlobals()
})

describe('TaskContentEditor: title and story points (TASK 110)', () => {
  it('prefills the title and the story points', async () => {
    const wrapper = await mountEditor()

    expect(value(wrapper, 'task-edit-title')).toBe('Fix login')
    expect(value(wrapper, 'task-edit-story-points')).toBe('5')
  })

  it('shows empty story points for a task without estimate', async () => {
    const wrapper = await mountEditor({ storyPoints: null })

    expect(value(wrapper, 'task-edit-story-points')).toBe('')
  })

  it('saves the edited title and story points with the version, without the unchanged description and DoD', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
    await save(wrapper)

    expect(patchBody(fetchMock)).toEqual({
      version: 3,
      title: 'Fix the login page',
      storyPoints: 8,
    })
    const events = wrapper.emitted('saved') as unknown[][] | undefined
    expect(events).toHaveLength(1)
    expect((events?.[0][0] as { title: string }).title).toBe('Fix the login page')
  })

  it('saves null story points when the field is emptied', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('')
    await save(wrapper)

    expect(patchBody(fetchMock).storyPoints).toBeNull()
  })

  it('sends only the version and the story points when only the story points changed (TASK 153)', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
    await save(wrapper)

    expect(patchBody(fetchMock)).toEqual({ version: 3, storyPoints: 8 })
  })

  it('shows the version conflict message and offers to reload the task (TASK 153)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => ({
        ok: false,
        status: 409,
        json: async () => ({
          error: 'Task "Fix login" was modified since you read it (version 3, current version 4): reload it and retry.',
          code: 'task_version_conflict',
        }),
      })),
    )
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
    await save(wrapper)

    expect(wrapper.get('[role="alert"]').text()).toContain('La tâche a été modifiée entre-temps')
    expect(wrapper.emitted('saved')).toBeUndefined()
    expect(value(wrapper, 'task-edit-title')).toBe('Fix the login page')

    await wrapper.get('[data-testid="task-edit-reload"]').trigger('click')

    expect(wrapper.emitted('reload')).toHaveLength(1)
  })

  it('does not offer to reload on another 409', async () => {
    mockApi(409, 'Task "Fix login" is in an active sprint: it is locked until the sprint is closed.')
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
    await save(wrapper)

    expect(wrapper.find('[data-testid="task-edit-reload"]').exists()).toBe(false)
  })

  it('shows the 409 message of the API without losing what was typed', async () => {
    const message = 'Task "Fix login" is in an active sprint: it is locked until the sprint is closed.'
    mockApi(409, message)
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
    await save(wrapper)

    expect(wrapper.get('[data-testid="task-edit-error"]').text()).toContain(message)
    expect(wrapper.emitted('saved')).toBeUndefined()
    expect(value(wrapper, 'task-edit-title')).toBe('Fix the login page')
    expect(value(wrapper, 'task-edit-story-points')).toBe('8')
  })
})

/**
 * TASK 166: the story points accept decimals (no step imposed, like the creation form) and a 422
 * problem+json refusal (#[MapRequestPayload] validation) shows the violation, not "HTTP 422".
 */
describe('TaskContentEditor: decimal story points and validation errors (TASK 166)', () => {
  it('saves decimal story points, submitted with Enter (native validation does not block 2.5)', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    const input = wrapper.get('[data-testid="task-edit-story-points"]')
    await input.setValue('2.5')
    expect((input.element as HTMLInputElement).validity.valid).toBe(true)

    // Enter in a field = implicit submission, which runs the browser's constraint validation.
    ;(wrapper.get('form').element as HTMLFormElement).requestSubmit()
    await flushPromises()

    expect(patchBody(fetchMock)).toEqual({ version: 3, storyPoints: 2.5 })
  })

  it('saves decimal story points with the save button', async () => {
    const fetchMock = mockApi()
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('2.5')
    await save(wrapper)

    expect(patchBody(fetchMock).storyPoints).toBe(2.5)
  })

  it('shows the violation message of a 422 problem+json refusal', async () => {
    const violation = 'This value should be either positive or zero.'
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => ({
        ok: false,
        status: 422,
        json: async () => ({
          type: 'https://symfony.com/errors/validation',
          title: 'Validation Failed',
          detail: `storyPoints: ${violation}`,
          violations: [{ propertyPath: 'storyPoints', title: violation, template: violation, parameters: {} }],
        }),
      })),
    )
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('-1')
    await save(wrapper)

    const alert = wrapper.get('[data-testid="task-edit-error"]').text()
    expect(alert).toContain(violation)
    expect(alert).not.toContain('HTTP 422')
    expect(wrapper.emitted('saved')).toBeUndefined()
    expect(value(wrapper, 'task-edit-story-points')).toBe('-1')
  })

  it('falls back to the problem+json detail when there is no violation', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => ({
        ok: false,
        status: 400,
        json: async () => ({ title: 'Bad Request', detail: 'Malformed story points.' }),
      })),
    )
    const wrapper = await mountEditor()

    await wrapper.get('[data-testid="task-edit-story-points"]').setValue('3')
    await save(wrapper)

    expect(wrapper.get('[data-testid="task-edit-error"]').text()).toContain('Malformed story points.')
  })
})
