import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import {
  callsTo,
  HAS_TASKS_ERROR,
  installProjectBackend,
  NAME_USED_ERROR,
  queryParam,
  type FakeProject,
} from '../testing/fakeProjectBackend'

/**
 * TASK 083: the "Projets" section (/projects, views/ProjectsView.vue), through the whole SPA.
 * Any developer manages any project, with the API of TASK 020 (client in api/projects.ts).
 *
 * - On load: GET /api/projects?includeArchived=1; one [data-testid="project-row"] per project,
 *   active and archived, in server order, with data-archived="true" | "false",
 *   [data-testid="project-name"] (the name) and, when the project has a URL, a link
 *   <a data-testid="project-url" href="<url>">.
 * - Creation: <form data-testid="project-create-form"> with inputs project-create-name and
 *   project-create-url; submitting POSTs {name, url} (blank url sent as "" or null or omitted),
 *   adds the row and empties the inputs.
 * - Edition: [data-testid="project-edit"] in a row opens <form data-testid="project-edit-form">
 *   with inputs project-edit-name and project-edit-url prefilled with the project; submitting
 *   PATCHes {name, url} and updates the row.
 * - Archiving: [data-testid="project-archive"] on active rows only; reactivation:
 *   [data-testid="project-reactivate"] on archived rows only; the row is updated.
 * - Deletion: [data-testid="project-delete"] on every row (the frontend does not know whether a
 *   project has tasks); it may open a confirmation ([data-testid="confirm-dialog-confirm"],
 *   components/confirm/ConfirmedAction.vue). 204: the row disappears. 409: the API message is
 *   shown and the row stays.
 * - Any refused operation shows the API message (or a non-empty message for a 422) in a
 *   [role="alert"] and changes nothing on screen.
 */

const KANBAI: FakeProject = { id: 1, name: 'Kanbai', url: 'https://kanbai.example.com', archived: false }
const LEGACY: FakeProject = { id: 2, name: 'Legacy', url: null, archived: true }
const WEBSITE: FakeProject = { id: 3, name: 'Website', url: 'http://gitlab/website', archived: false }

async function openProjects(projects: FakeProject[] = [KANBAI, LEGACY, WEBSITE], withTasks: number[] = []) {
  installAccountBackend()
  const fake = installProjectBackend({ projects, withTasks })
  const { wrapper } = await mountApp('/projects')
  await flushPromises()
  return { wrapper, ...fake }
}

function rows(wrapper: VueWrapper): DOMWrapper<Element>[] {
  return wrapper.findAll('[data-testid="project-row"]')
}

function names(wrapper: VueWrapper): string[] {
  return rows(wrapper).map((row) => row.get('[data-testid="project-name"]').text().trim())
}

function row(wrapper: VueWrapper, name: string): DOMWrapper<Element> {
  const found = rows(wrapper).find((r) => r.get('[data-testid="project-name"]').text().trim() === name)
  expect(found, `row ${name}`).toBeDefined()
  return found!
}

function alerts(wrapper: VueWrapper): string {
  return wrapper.findAll('[role="alert"]').map((alert) => alert.text()).join(' ')
}

async function confirmIfAsked(wrapper: VueWrapper): Promise<void> {
  const confirm = wrapper.find('[data-testid="confirm-dialog-confirm"]')
  if (confirm.exists()) {
    await confirm.trigger('click')
    await flushPromises()
  }
}

describe('ProjectsView (TASK 083)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('lists the active and archived projects', async () => {
    const { wrapper, calls } = await openProjects()

    expect(wrapper.find('[data-testid="view-projects"]').exists()).toBe(true)
    const lists = callsTo(calls, 'GET', '/api/projects')
    expect(lists.length).toBeGreaterThanOrEqual(1)
    expect(queryParam(lists[0], 'includeArchived')).toBe('1')

    expect(names(wrapper)).toEqual(['Kanbai', 'Legacy', 'Website'])
    expect(rows(wrapper).map((r) => r.attributes('data-archived'))).toEqual(['false', 'true', 'false'])
    expect(row(wrapper, 'Kanbai').get('a[data-testid="project-url"]').attributes('href')).toBe('https://kanbai.example.com')
    expect(row(wrapper, 'Website').get('a[data-testid="project-url"]').attributes('href')).toBe('http://gitlab/website')
    expect(row(wrapper, 'Legacy').find('a[data-testid="project-url"]').exists()).toBe(false)
  })

  it('shows the « Projets » title once (TASK 189)', async () => {
    const { wrapper } = await openProjects()

    const titles = wrapper.findAll('h1, h2, h3').filter((heading) => heading.text().trim() === 'Projets')
    expect(titles).toHaveLength(1)
  })

  it('offers archiving on active projects and reactivation on archived ones', async () => {
    const { wrapper } = await openProjects()

    expect(row(wrapper, 'Kanbai').find('[data-testid="project-archive"]').exists()).toBe(true)
    expect(row(wrapper, 'Kanbai').find('[data-testid="project-reactivate"]').exists()).toBe(false)
    expect(row(wrapper, 'Legacy').find('[data-testid="project-archive"]').exists()).toBe(false)
    expect(row(wrapper, 'Legacy').find('[data-testid="project-reactivate"]').exists()).toBe(true)
    for (const r of rows(wrapper)) {
      expect(r.find('[data-testid="project-edit"]').exists()).toBe(true)
      expect(r.find('[data-testid="project-delete"]').exists()).toBe(true)
    }
  })

  it('creates a project', async () => {
    const { wrapper, backend, calls } = await openProjects()

    await wrapper.get('[data-testid="project-create-name"]').setValue('Mobile app')
    await wrapper.get('[data-testid="project-create-url"]').setValue('http://gitlab/mobile')
    await wrapper.get('[data-testid="project-create-form"]').trigger('submit')
    await flushPromises()

    const posts = callsTo(calls, 'POST', '/api/projects')
    expect(posts).toHaveLength(1)
    expect(posts[0].body).toMatchObject({ name: 'Mobile app', url: 'http://gitlab/mobile' })
    expect(backend.projects.map((p) => p.name)).toContain('Mobile app')

    expect(names(wrapper)).toContain('Mobile app')
    expect(row(wrapper, 'Mobile app').attributes('data-archived')).toBe('false')
    expect(row(wrapper, 'Mobile app').get('a[data-testid="project-url"]').attributes('href')).toBe('http://gitlab/mobile')
    expect((wrapper.get('[data-testid="project-create-name"]').element as HTMLInputElement).value).toBe('')
    expect((wrapper.get('[data-testid="project-create-url"]').element as HTMLInputElement).value).toBe('')
  })

  it('creates a project without URL', async () => {
    const { wrapper, calls } = await openProjects([])

    await wrapper.get('[data-testid="project-create-name"]').setValue('Mobile app')
    await wrapper.get('[data-testid="project-create-form"]').trigger('submit')
    await flushPromises()

    const body = callsTo(calls, 'POST', '/api/projects')[0].body as { name: string; url?: string | null }
    expect(body.name).toBe('Mobile app')
    expect([undefined, null, '']).toContain(body.url)
    expect(names(wrapper)).toEqual(['Mobile app'])
    expect(row(wrapper, 'Mobile app').find('a[data-testid="project-url"]').exists()).toBe(false)
  })

  it('shows why a creation is refused and adds nothing', async () => {
    const { wrapper } = await openProjects()

    await wrapper.get('[data-testid="project-create-name"]').setValue('kanbai')
    await wrapper.get('[data-testid="project-create-form"]').trigger('submit')
    await flushPromises()

    expect(alerts(wrapper)).toContain(NAME_USED_ERROR)
    expect(names(wrapper)).toEqual(['Kanbai', 'Legacy', 'Website'])
  })

  it('shows an invalid URL refusal', async () => {
    const { wrapper, backend } = await openProjects()

    await wrapper.get('[data-testid="project-create-name"]').setValue('Mobile app')
    await wrapper.get('[data-testid="project-create-url"]').setValue('not a url')
    await wrapper.get('[data-testid="project-create-form"]').trigger('submit')
    await flushPromises()

    expect(alerts(wrapper).trim()).not.toBe('')
    expect(backend.projects).toHaveLength(3)
    expect(names(wrapper)).not.toContain('Mobile app')
  })

  it('renames a project and changes its URL', async () => {
    const { wrapper, backend, calls } = await openProjects()

    await row(wrapper, 'Kanbai').get('[data-testid="project-edit"]').trigger('click')
    await flushPromises()
    const name = wrapper.get('[data-testid="project-edit-name"]')
    const url = wrapper.get('[data-testid="project-edit-url"]')
    expect((name.element as HTMLInputElement).value).toBe('Kanbai')
    expect((url.element as HTMLInputElement).value).toBe('https://kanbai.example.com')

    await name.setValue('Kanbai 2')
    await url.setValue('http://gitlab/kanbai')
    await wrapper.get('[data-testid="project-edit-form"]').trigger('submit')
    await flushPromises()

    const patches = callsTo(calls, 'PATCH', '/api/projects/1')
    expect(patches).toHaveLength(1)
    expect(patches[0].body).toMatchObject({ name: 'Kanbai 2', url: 'http://gitlab/kanbai' })
    expect(backend.projects.find((p) => p.id === 1)).toMatchObject({ name: 'Kanbai 2', url: 'http://gitlab/kanbai' })

    expect(names(wrapper)).toContain('Kanbai 2')
    expect(names(wrapper)).not.toContain('Kanbai')
    expect(row(wrapper, 'Kanbai 2').get('a[data-testid="project-url"]').attributes('href')).toBe('http://gitlab/kanbai')
  })

  it('removes the URL of a project', async () => {
    const { wrapper, backend } = await openProjects()

    await row(wrapper, 'Website').get('[data-testid="project-edit"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="project-edit-url"]').setValue('')
    await wrapper.get('[data-testid="project-edit-form"]').trigger('submit')
    await flushPromises()

    expect(backend.projects.find((p) => p.id === 3)?.url).toBeNull()
    expect(row(wrapper, 'Website').find('a[data-testid="project-url"]').exists()).toBe(false)
  })

  it('edits an archived project, which stays archived', async () => {
    const { wrapper, backend } = await openProjects()

    await row(wrapper, 'Legacy').get('[data-testid="project-edit"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="project-edit-name"]').setValue('Legacy app')
    await wrapper.get('[data-testid="project-edit-form"]').trigger('submit')
    await flushPromises()

    expect(backend.projects.find((p) => p.id === 2)).toMatchObject({ name: 'Legacy app', archived: true })
    expect(row(wrapper, 'Legacy app').attributes('data-archived')).toBe('true')
  })

  it('shows why a rename is refused and keeps the row', async () => {
    const { wrapper, backend } = await openProjects()

    await row(wrapper, 'Website').get('[data-testid="project-edit"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="project-edit-name"]').setValue('LEGACY')
    await wrapper.get('[data-testid="project-edit-form"]').trigger('submit')
    await flushPromises()

    expect(alerts(wrapper)).toContain(NAME_USED_ERROR)
    expect(backend.projects.find((p) => p.id === 3)?.name).toBe('Website')
    expect(names(wrapper)).toEqual(['Kanbai', 'Legacy', 'Website'])
  })

  it('archives a project', async () => {
    const { wrapper, backend, calls } = await openProjects()

    await row(wrapper, 'Kanbai').get('[data-testid="project-archive"]').trigger('click')
    await flushPromises()
    await confirmIfAsked(wrapper)

    expect(callsTo(calls, 'POST', '/api/projects/1/archive')).toHaveLength(1)
    expect(backend.projects.find((p) => p.id === 1)?.archived).toBe(true)
    const kanbai = row(wrapper, 'Kanbai')
    expect(kanbai.attributes('data-archived')).toBe('true')
    expect(kanbai.find('[data-testid="project-archive"]').exists()).toBe(false)
    expect(kanbai.find('[data-testid="project-reactivate"]').exists()).toBe(true)
  })

  it('reactivates a project', async () => {
    const { wrapper, backend, calls } = await openProjects()

    await row(wrapper, 'Legacy').get('[data-testid="project-reactivate"]').trigger('click')
    await flushPromises()
    await confirmIfAsked(wrapper)

    expect(callsTo(calls, 'POST', '/api/projects/2/reactivate')).toHaveLength(1)
    expect(backend.projects.find((p) => p.id === 2)?.archived).toBe(false)
    const legacy = row(wrapper, 'Legacy')
    expect(legacy.attributes('data-archived')).toBe('false')
    expect(legacy.find('[data-testid="project-archive"]').exists()).toBe(true)
    expect(legacy.find('[data-testid="project-reactivate"]').exists()).toBe(false)
  })

  it('deletes a project without task', async () => {
    const { wrapper, backend, calls } = await openProjects()

    await row(wrapper, 'Website').get('[data-testid="project-delete"]').trigger('click')
    await flushPromises()
    await confirmIfAsked(wrapper)

    expect(callsTo(calls, 'DELETE', '/api/projects/3')).toHaveLength(1)
    expect(backend.projects.map((p) => p.id)).toEqual([1, 2])
    expect(names(wrapper)).toEqual(['Kanbai', 'Legacy'])
  })

  it('refuses to delete a project with tasks and says why', async () => {
    const { wrapper, backend } = await openProjects(undefined, [1])

    await row(wrapper, 'Kanbai').get('[data-testid="project-delete"]').trigger('click')
    await flushPromises()
    await confirmIfAsked(wrapper)

    expect(alerts(wrapper)).toContain(HAS_TASKS_ERROR)
    expect(backend.projects).toHaveLength(3)
    expect(names(wrapper)).toEqual(['Kanbai', 'Legacy', 'Website'])
  })
})
