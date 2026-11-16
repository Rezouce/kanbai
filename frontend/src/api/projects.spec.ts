import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  archiveProject,
  createProject,
  deleteProject,
  listProjects,
  reactivateProject,
  searchProjects,
  updateProject,
} from './projects'
import { callsTo, HAS_TASKS_ERROR, installProjectBackend, NAME_USED_ERROR, queryParam } from '../testing/fakeProjectBackend'

/**
 * TASK 083: frontend/src/api/projects.ts, the client of the project API (TASK 020).
 *
 * - `Project` = {id, name, url: string | null, archived}.
 * - listProjects(includeArchived = false): GET /api/projects (with includeArchived=1 when asked).
 * - searchProjects(q): GET /api/projects?q=<q trimmed> (URL-encoded), the autocomplete.
 * - createProject({name, url?}): POST /api/projects.
 * - updateProject(id, {name?, url?}): PATCH /api/projects/{id} with only the given keys.
 * - deleteProject(id): DELETE /api/projects/{id}, resolves with nothing.
 * - archiveProject(id) / reactivateProject(id): POST /api/projects/{id}/archive|reactivate.
 * Every function throws an Error on a non-2xx response, whose message is the API {"error"}
 * when there is one (409), and a non-empty message otherwise (422, 404...).
 */

const KANBAI = { id: 1, name: 'Kanbai', url: 'https://kanbai.example.com', archived: false }
const LEGACY = { id: 2, name: 'Legacy', url: null, archived: true }
const KANBOARD = { id: 3, name: 'Kanboard', url: null, archived: false }

describe('api/projects (TASK 083)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('lists the active projects', async () => {
    const { calls } = installProjectBackend({ projects: [KANBAI, LEGACY, KANBOARD] })

    const projects = await listProjects()

    expect(projects).toEqual([KANBAI, KANBOARD])
    expect(calls).toHaveLength(1)
    expect(calls[0].method).toBe('GET')
    expect(calls[0].url.split('?')[0]).toBe('/api/projects')
    expect(queryParam(calls[0], 'q')).toBeNull()
  })

  it('lists the archived projects too when asked', async () => {
    const { calls } = installProjectBackend({ projects: [KANBAI, LEGACY, KANBOARD] })

    const projects = await listProjects(true)

    expect(projects).toEqual([KANBAI, KANBOARD, LEGACY])
    expect(queryParam(calls[0], 'includeArchived')).toBe('1')
  })

  it('searches the projects with ?q=, trimmed and encoded', async () => {
    const { calls } = installProjectBackend({ projects: [KANBAI, LEGACY, KANBOARD, { id: 4, name: 'R&D 50%', url: null, archived: false }] })

    expect(await searchProjects('  kan  ')).toEqual([KANBAI, KANBOARD])
    expect(await searchProjects('R&D 50%')).toEqual([{ id: 4, name: 'R&D 50%', url: null, archived: false }])

    expect(calls.map((call) => call.method)).toEqual(['GET', 'GET'])
    expect(calls.map((call) => call.url.split('?')[0])).toEqual(['/api/projects', '/api/projects'])
    expect(queryParam(calls[0], 'q')).toBe('kan')
    expect(queryParam(calls[1], 'q')).toBe('R&D 50%')
    expect(queryParam(calls[1], 'includeArchived')).toBeNull()
  })

  it('searches the archived projects too when asked (TASK 167)', async () => {
    const { calls } = installProjectBackend({ projects: [KANBAI, LEGACY, KANBOARD] })

    expect(await searchProjects(' leg ', true)).toEqual([LEGACY])

    expect(queryParam(calls[0], 'q')).toBe('leg')
    expect(queryParam(calls[0], 'includeArchived')).toBe('1')
  })

  it('creates a project', async () => {
    const { backend, calls } = installProjectBackend()

    const project = await createProject({ name: 'Website', url: 'http://gitlab/web' })

    expect(project).toEqual({ id: 1, name: 'Website', url: 'http://gitlab/web', archived: false })
    expect(backend.projects).toHaveLength(1)
    expect(callsTo(calls, 'POST', '/api/projects')).toHaveLength(1)
    expect(calls[0].body).toMatchObject({ name: 'Website', url: 'http://gitlab/web' })
  })

  it('reports a used name with the API message', async () => {
    installProjectBackend({ projects: [KANBAI] })

    await expect(createProject({ name: 'kanbai' })).rejects.toThrow(NAME_USED_ERROR)
  })

  it('rejects an invalid project with a non-empty message', async () => {
    installProjectBackend()

    const error = await createProject({ name: '   ' }).catch((e: unknown) => e)

    expect(error).toBeInstanceOf(Error)
    expect((error as Error).message.trim()).not.toBe('')
  })

  it('updates only the given keys', async () => {
    const { backend, calls } = installProjectBackend({ projects: [KANBAI] })

    const renamed = await updateProject(1, { name: 'Kanbai 2' })
    expect(renamed).toEqual({ ...KANBAI, name: 'Kanbai 2' })
    expect(calls[0].method).toBe('PATCH')
    expect(calls[0].url).toBe('/api/projects/1')
    expect(calls[0].body).toEqual({ name: 'Kanbai 2' })

    const cleared = await updateProject(1, { url: null })
    expect(cleared.url).toBeNull()
    expect(calls[1].body).toEqual({ url: null })
    expect(backend.projects[0]).toEqual({ ...KANBAI, name: 'Kanbai 2', url: null })
  })

  it('deletes a project without task', async () => {
    const { backend, calls } = installProjectBackend({ projects: [KANBAI] })

    await expect(deleteProject(1)).resolves.toBeUndefined()

    expect(calls).toEqual([{ method: 'DELETE', url: '/api/projects/1', body: undefined }])
    expect(backend.projects).toEqual([])
  })

  it('reports the refusal to delete a project with tasks', async () => {
    const { backend } = installProjectBackend({ projects: [KANBAI], withTasks: [1] })

    await expect(deleteProject(1)).rejects.toThrow(HAS_TASKS_ERROR)
    expect(backend.projects).toHaveLength(1)
  })

  it('archives and reactivates a project', async () => {
    const { calls } = installProjectBackend({ projects: [KANBAI] })

    expect(await archiveProject(1)).toEqual({ ...KANBAI, archived: true })
    expect(await reactivateProject(1)).toEqual(KANBAI)

    expect(calls.map((call) => `${call.method} ${call.url}`)).toEqual([
      'POST /api/projects/1/archive',
      'POST /api/projects/1/reactivate',
    ])
  })
})
