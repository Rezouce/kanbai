import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import {
  ALICE,
  CAROL,
  editRefusalMessages,
  installTaskBackend,
  noActions,
  taskDetail,
  type FakeTaskBackend,
} from '../testing/fakeTaskBackend'
import TaskContentEditor from '../components/task/TaskContentEditor.vue'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'

/**
 * TASK 110: editing a task from its detail page (/tasks/:id).
 *
 * API used (TASK 027 / 028 / 031, see tests/Functional for PATCH /api/tasks/{id}):
 * - GET /api/tasks/{id} -> actions.edit: false for an archived task or a task in an active sprint;
 * - PATCH /api/tasks/{id} {title?, description?, dod?, storyPoints?} -> 200 the task JSON |
 *   409 {"error"} task locked in an active sprint / archived | 422 {"error"} invalid value. An
 *   actual change of the content of a Ready for work task resets its approvals (TASK 031).
 *
 * UI contract:
 * - action-edit is offered when actions.edit is true AND the task is not blocked (a blocked task is
 *   locked; the API stays the authority);
 * - a click on action-edit mounts TaskContentEditor in the page, with the current values:
 *   input[data-testid="task-edit-title"] (title), input[data-testid="task-edit-story-points"]
 *   (story points, empty for null), the rich editors of task-edit-description / task-edit-dod;
 * - task-edit-save sends ONE PATCH /api/tasks/{id} with the edited title, description, DoD and
 *   story points (a number, null when emptied); on success the editor closes and the task is
 *   reloaded from the API (GET /api/tasks/{id} after the PATCH): Ready for work tag and approvals
 *   follow the backend;
 * - a refusal (409, 422): the backend message in a [role="alert"], the editor stays open and keeps
 *   what was typed, the detail shown is unchanged.
 */

type Doc = Record<string, unknown>
const doc = (value: string): Doc => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: value }] }] })

/** A task of the backlog (or of a sprint not started): editable. */
const editable = (overrides: Doc = {}) => taskDetail(7, { title: 'Fix login', storyPoints: 3, actions: noActions({ edit: true }), ...overrides })

function setup(backend: Partial<FakeTaskBackend>) {
  installAccountBackend()
  return installTaskBackend(backend)
}

function editor(wrapper: VueWrapper) {
  return wrapper.findComponent(TaskContentEditor)
}

async function openEditor(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="action-edit"]').trigger('click')
  await flushPromises()
  await nextTick()
}

/** Replaces the content of the rich editor of the given section (task-edit-description / task-edit-dod). */
async function setRichText(wrapper: VueWrapper, section: string, value: Doc): Promise<void> {
  const rich = wrapper.get(`[data-testid="${section}"]`).findComponent(RichTextEditor)
  expect(rich.exists()).toBe(true)
  rich.vm.$emit('update:modelValue', value)
  await nextTick()
}

async function save(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[data-testid="task-edit-save"]').trigger('click')
  await flushPromises()
  await nextTick()
}

function patches(calls: Array<{ method: string; url: string; body?: unknown }>) {
  return calls.filter((call) => call.method === 'PATCH')
}

function alerts(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[role="alert"]').map((alert) => alert.text())
}

function inputValue(wrapper: VueWrapper, testId: string): string {
  return (wrapper.get(`[data-testid="${testId}"]`).element as HTMLInputElement).value
}

describe('editing a task from its detail page (TASK 110)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('opening the editor', () => {
    it('mounts TaskContentEditor with the current values when Edit is clicked on an editable task', async () => {
      setup({ details: { 7: editable({ description: doc('Users cannot log in'), dod: doc('Login works') }) } })
      const { wrapper } = await mountApp('/tasks/7')
      expect(editor(wrapper).exists()).toBe(false)

      await openEditor(wrapper)

      expect(editor(wrapper).exists()).toBe(true)
      expect(inputValue(wrapper, 'task-edit-title')).toBe('Fix login')
      expect(inputValue(wrapper, 'task-edit-story-points')).toBe('3')
      expect(wrapper.get('[data-testid="task-edit-description"]').findComponent(RichTextEditor).props('modelValue')).toEqual(doc('Users cannot log in'))
      expect(wrapper.get('[data-testid="task-edit-dod"]').findComponent(RichTextEditor).props('modelValue')).toEqual(doc('Login works'))
    })

    it('sends ONE PATCH /api/tasks/{id} when the editor is saved', async () => {
      const { calls } = setup({ details: { 7: editable() } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
      await save(wrapper)

      const sent = patches(calls)
      expect(sent).toHaveLength(1)
      expect(sent[0].url).toBe('/api/tasks/7')
      expect(sent[0].body).toMatchObject({ title: 'Fix the login page' })
    })

    it('closes the editor without sending anything on Cancel', async () => {
      const { calls } = setup({ details: { 7: editable() } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Something else')
      await wrapper.get('[data-testid="task-edit-cancel"]').trigger('click')
      await flushPromises()

      expect(editor(wrapper).exists()).toBe(false)
      expect(patches(calls)).toEqual([])
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Fix login')
    })
  })

  describe('saving', () => {
    it('persists the title, the description, the DoD and the story points, shown after a reload of the page', async () => {
      const { calls } = setup({ details: { 7: editable({ description: doc('Old description'), dod: doc('Old DoD') }) } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
      await setRichText(wrapper, 'task-edit-description', doc('New description'))
      await setRichText(wrapper, 'task-edit-dod', doc('New DoD'))
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
      await save(wrapper)

      const sent = patches(calls)
      expect(sent).toHaveLength(1)
      expect(sent[0].body).toMatchObject({
        title: 'Fix the login page',
        description: doc('New description'),
        dod: doc('New DoD'),
        storyPoints: 8,
      })

      // The task is reloaded from the API after the PATCH, the editor is closed.
      const patchIndex = calls.findIndex((call) => call.method === 'PATCH')
      expect(calls.slice(patchIndex + 1).some((call) => call.method === 'GET' && call.url.split('?')[0] === '/api/tasks/7')).toBe(true)
      expect(editor(wrapper).exists()).toBe(false)
      expect(alerts(wrapper)).toEqual([])
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Fix the login page')
      expect(wrapper.get('[data-testid="task-detail-description"]').text()).toContain('New description')
      expect(wrapper.get('[data-testid="task-detail-dod"]').text()).toContain('New DoD')
      expect(wrapper.get('[data-testid="task-detail-story-points"]').text()).toBe('8')

      // Reload of the page: the values come from the API.
      wrapper.unmount()
      const reloaded = (await mountApp('/tasks/7')).wrapper
      expect(reloaded.get('[data-testid="task-detail-title"]').text()).toBe('Fix the login page')
      expect(reloaded.get('[data-testid="task-detail-description"]').text()).toContain('New description')
      expect(reloaded.get('[data-testid="task-detail-dod"]').text()).toContain('New DoD')
      expect(reloaded.get('[data-testid="task-detail-story-points"]').text()).toBe('8')
    })

    it('sends null story points when the field is emptied', async () => {
      const { calls } = setup({ details: { 7: editable({ storyPoints: 5 }) } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('')
      await save(wrapper)

      expect(patches(calls)[0].body).toMatchObject({ storyPoints: null })
      expect(wrapper.get('[data-testid="task-detail-story-points"]').text()).toBe('-')
    })

    it('removes the Ready for work tag after a title change of a Ready for work task (approvals reset, TASK 031)', async () => {
      setup({
        details: {
          7: editable({ readyForWork: true, approvals: [ALICE, CAROL], approvalCount: 2, requiredApprovals: 2, creator: CAROL }),
        },
      })
      const { wrapper } = await mountApp('/tasks/7')
      expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(true)

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
      await save(wrapper)

      expect(wrapper.find('[data-testid="task-detail-ready"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-approval-count"]').text()).toBe('0 / 2')
      expect(wrapper.findAll('[data-testid^="task-detail-approval-"]').filter((item) => item.attributes('data-testid') !== 'task-detail-approval-count')).toHaveLength(0)
    })
  })

  /**
   * TASK 153: optimistic concurrency control (TASK 136). The PATCH carries the `version` of the
   * loaded task and ONLY the fields actually changed in the editor. A 409
   * {"code": "task_version_conflict"} shows "La tâche a été modifiée entre-temps" in a
   * [role="alert"] with a button task-edit-reload: a click reloads the task from the API
   * (GET /api/tasks/{id}) and the editor shows the fresh values (and version).
   */
  describe('concurrent edits (TASK 153)', () => {
    it('sends the loaded version and only the changed fields', async () => {
      const { calls } = setup({ details: { 7: editable({ version: 4 }) } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
      await save(wrapper)

      expect(patches(calls)).toHaveLength(1)
      expect(patches(calls)[0].body).toEqual({ version: 4, storyPoints: 8 })
    })

    it('does not overwrite a concurrent change: 409 message, then reload with the fresh values', async () => {
      const { backend, calls } = setup({ details: { 7: editable({ version: 4 }) } })
      const { wrapper } = await mountApp('/tasks/7')
      await openEditor(wrapper)

      // Somebody else renames the task after this page loaded it.
      backend.details[7].title = 'Fix the login page (Bob)'
      backend.details[7].version = 5
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
      await save(wrapper)

      expect(patches(calls)).toHaveLength(1)
      expect(alerts(wrapper).some((alert) => alert.includes('La tâche a été modifiée entre-temps'))).toBe(true)
      expect(backend.details[7].title).toBe('Fix the login page (Bob)')
      expect(backend.details[7].storyPoints).toBe(3)
      expect(editor(wrapper).exists()).toBe(true)

      const getsBefore = calls.filter((call) => call.method === 'GET' && call.url.split('?')[0] === '/api/tasks/7').length
      await wrapper.get('[data-testid="task-edit-reload"]').trigger('click')
      await flushPromises()
      await nextTick()

      expect(calls.filter((call) => call.method === 'GET' && call.url.split('?')[0] === '/api/tasks/7').length).toBe(getsBefore + 1)
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Fix the login page (Bob)')
      expect(editor(wrapper).exists()).toBe(true)
      expect(inputValue(wrapper, 'task-edit-title')).toBe('Fix the login page (Bob)')
      expect(alerts(wrapper).some((alert) => alert.includes('La tâche a été modifiée entre-temps'))).toBe(false)

      // Saved again on the fresh state: accepted.
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
      await save(wrapper)

      expect(patches(calls)[1].body).toEqual({ version: 5, storyPoints: 8 })
      expect(editor(wrapper).exists()).toBe(false)
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Fix the login page (Bob)')
      expect(wrapper.get('[data-testid="task-detail-story-points"]').text()).toBe('8')
    })
  })

  describe('locked tasks', () => {
    it('does not offer the edition of a task in an active sprint', async () => {
      setup({ details: { 7: editable({ status: 'in_progress', actions: noActions({ edit: false, statusTargets: ['todo', 'done'] }) }) }, activeSprintTaskIds: [7] })
      const { wrapper } = await mountApp('/tasks/7')

      expect(wrapper.find('[data-testid="action-edit"]').exists()).toBe(false)
      expect(editor(wrapper).exists()).toBe(false)
    })

    it('shows the 409 of the backend when the task entered an active sprint after the page was loaded, keeping what was typed', async () => {
      const { backend, calls } = setup({ details: { 7: editable({ description: doc('Old description') }) } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      // The sprint of the task is started by somebody else: the API now refuses any change.
      backend.activeSprintTaskIds.push(7)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
      await setRichText(wrapper, 'task-edit-description', doc('New description'))
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
      await save(wrapper)

      expect(patches(calls)).toHaveLength(1)
      const message = editRefusalMessages.activeSprint('Fix login')
      expect(alerts(wrapper).some((alert) => alert.includes(message))).toBe(true)
      // Nothing lost: the editor is still open with what was typed.
      expect(editor(wrapper).exists()).toBe(true)
      expect(inputValue(wrapper, 'task-edit-title')).toBe('Fix the login page')
      expect(inputValue(wrapper, 'task-edit-story-points')).toBe('8')
      expect(wrapper.get('[data-testid="task-edit-description"]').findComponent(RichTextEditor).props('modelValue')).toEqual(doc('New description'))
      // The detail shown is unchanged.
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Fix login')
      expect(wrapper.get('[data-testid="task-detail-story-points"]').text()).toBe('3')
    })

    it('shows the 409 of the backend for an archived task, keeping what was typed', async () => {
      const { calls } = setup({
        details: { 7: editable() },
        editRefusals: { 7: { status: 409, error: editRefusalMessages.archived('Fix login') } },
      })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
      await save(wrapper)

      expect(patches(calls)).toHaveLength(1)
      expect(alerts(wrapper).some((alert) => alert.includes(editRefusalMessages.archived('Fix login')))).toBe(true)
      expect(editor(wrapper).exists()).toBe(true)
      expect(inputValue(wrapper, 'task-edit-title')).toBe('Fix the login page')
    })

    it('shows the 422 of the backend, keeping what was typed', async () => {
      const refusal = 'description: node type "video" is not allowed'
      setup({ details: { 7: editable() }, editRefusals: { 7: { status: 422, error: refusal } } })
      const { wrapper } = await mountApp('/tasks/7')

      await openEditor(wrapper)
      await wrapper.get('[data-testid="task-edit-title"]').setValue('Fix the login page')
      await wrapper.get('[data-testid="task-edit-story-points"]').setValue('8')
      await save(wrapper)

      expect(alerts(wrapper).some((alert) => alert.includes(refusal))).toBe(true)
      expect(editor(wrapper).exists()).toBe(true)
      expect(inputValue(wrapper, 'task-edit-title')).toBe('Fix the login page')
      expect(inputValue(wrapper, 'task-edit-story-points')).toBe('8')
      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Fix login')
    })
  })
})
