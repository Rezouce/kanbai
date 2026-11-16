import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import ProjectAutocomplete from './ProjectAutocomplete.vue'
import { callsTo, installProjectBackend, queryParam } from '../../testing/fakeProjectBackend'

/**
 * TASK 083: ProjectAutocomplete.vue, the reusable project name field (used by the task creation
 * form of TASK 085, which sends the chosen name as `projectName` to POST /api/tasks: the backend
 * reuses the active project of that name or creates a new one at validation time).
 *
 * - v-model on the typed name: prop `modelValue` (string), emits `update:modelValue` (string) on
 *   every keystroke; also emits `select` with the Project when a suggestion is picked.
 * - <input data-testid="project-autocomplete-input"> showing modelValue.
 * - Typing a non-blank text calls GET /api/projects?q=<trimmed text> (searchProjects of
 *   api/projects.ts), possibly debounced (at most 300 ms). Blank text: no request, no suggestion.
 * - Suggestions: one [data-testid="project-suggestion"] per returned project, text = its name,
 *   clickable (mousedown or click). Archived projects are never proposed, even if returned.
 *   Picking one emits update:modelValue with the project name and `select`, and hides the list.
 * - When the trimmed text matches no proposed project name (case-insensitively), a
 *   [data-testid="project-new-hint"] says a new project of that name will be created; it contains
 *   the trimmed text. No project is ever created by the field itself (no POST).
 */

const KANBAI = { id: 1, name: 'Kanbai', url: null, archived: false }
const KANBOARD = { id: 2, name: 'Kanboard', url: 'http://gitlab/kanboard', archived: false }
const KANBAN_LEGACY = { id: 3, name: 'Kanban legacy', url: null, archived: true }
const WEBSITE = { id: 4, name: 'Website', url: null, archived: false }
const PROJECTS = [KANBAI, KANBOARD, KANBAN_LEGACY, WEBSITE]

function mountField(modelValue = ''): VueWrapper {
  const wrapper: VueWrapper = mount(ProjectAutocomplete, {
    attachTo: document.body,
    props: {
      modelValue,
      'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }),
    },
  })
  return wrapper
}

async function type(wrapper: VueWrapper, text: string): Promise<void> {
  await wrapper.get('[data-testid="project-autocomplete-input"]').setValue(text)
  await flushPromises()
}

/** Waits past the debounce (if any) and for the suggestions request to be answered. */
async function settle(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 350))
  await flushPromises()
}

function suggestions(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid="project-suggestion"]').map((item) => item.text().trim())
}

async function pick(wrapper: VueWrapper, name: string): Promise<void> {
  const item = wrapper.findAll('[data-testid="project-suggestion"]').find((s) => s.text().trim() === name)
  expect(item, `suggestion ${name}`).toBeDefined()
  await item!.trigger('mousedown')
  await item!.trigger('click')
  await flushPromises()
}

describe('ProjectAutocomplete (TASK 083)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('shows the model value in the input', () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField('Kanbai')

    expect((wrapper.get('[data-testid="project-autocomplete-input"]').element as HTMLInputElement).value).toBe('Kanbai')
  })

  it('emits the typed name on input', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'Kan')

    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['Kan'])
  })

  it('proposes the existing projects matching the typed text, with ?q=', async () => {
    const { calls } = installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, '  kan ')
    await settle()

    expect(suggestions(wrapper)).toEqual(['Kanbai', 'Kanboard'])
    const searches = callsTo(calls, 'GET', '/api/projects')
    expect(searches.length).toBeGreaterThanOrEqual(1)
    expect(queryParam(searches.at(-1)!, 'q')).toBe('kan')
  })

  it('never proposes an archived project', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'Kanban')
    await settle()

    expect(suggestions(wrapper)).toEqual([])
  })

  it('hides archived projects even if the API returned them', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => ({
        ok: true,
        status: 200,
        json: async () => [KANBAI, KANBAN_LEGACY, KANBOARD],
        text: async () => JSON.stringify([KANBAI, KANBAN_LEGACY, KANBOARD]),
      })),
    )
    const wrapper = mountField()

    await type(wrapper, 'Kan')
    await settle()

    expect(suggestions(wrapper)).toEqual(['Kanbai', 'Kanboard'])
  })

  it('does not search for a blank text', async () => {
    const { calls } = installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, '   ')
    await settle()

    expect(calls).toEqual([])
    expect(suggestions(wrapper)).toEqual([])
  })

  it('clears the suggestions when the text becomes blank', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'Kan')
    await settle()
    expect(suggestions(wrapper)).not.toEqual([])

    await type(wrapper, '')
    await settle()

    expect(suggestions(wrapper)).toEqual([])
  })

  it('selects a proposed project', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'kanb')
    await settle()
    await pick(wrapper, 'Kanboard')

    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['Kanboard'])
    expect(wrapper.emitted('select')?.at(-1)).toEqual([KANBOARD])
    expect((wrapper.get('[data-testid="project-autocomplete-input"]').element as HTMLInputElement).value).toBe('Kanboard')
    expect(suggestions(wrapper)).toEqual([])
  })

  it('announces a new project for an unknown name, without creating it', async () => {
    const { calls } = installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, '  Mobile app ')
    await settle()

    expect(suggestions(wrapper)).toEqual([])
    const hint = wrapper.find('[data-testid="project-new-hint"]')
    expect(hint.exists()).toBe(true)
    expect(hint.text()).toContain('Mobile app')
    expect(calls.filter((call) => call.method !== 'GET')).toEqual([])
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['  Mobile app '])
  })

  it('announces a new project when the text only partially matches existing names', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'Kanb')
    await settle()

    expect(suggestions(wrapper)).toEqual(['Kanbai', 'Kanboard'])
    expect(wrapper.find('[data-testid="project-new-hint"]').text()).toContain('Kanb')
  })

  it('does not announce a new project when the name matches an existing one, whatever the case', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'website')
    await settle()

    expect(suggestions(wrapper)).toEqual(['Website'])
    expect(wrapper.find('[data-testid="project-new-hint"]').exists()).toBe(false)
  })

  it('does not announce anything for a blank text', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, '  ')
    await settle()

    expect(wrapper.find('[data-testid="project-new-hint"]').exists()).toBe(false)
  })

  it('says that an archived project must be reactivated instead of announcing a new one (TASK 167)', async () => {
    const { calls } = installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, ' kanban LEGACY ')
    await settle()

    const searches = callsTo(calls, 'GET', '/api/projects')
    expect(queryParam(searches.at(-1)!, 'includeArchived')).toBe('1')
    expect(suggestions(wrapper)).toEqual([])
    expect(wrapper.find('[data-testid="project-new-hint"]').exists()).toBe(false)
    const hint = wrapper.find('[data-testid="project-archived-hint"]')
    expect(hint.exists()).toBe(true)
    expect(hint.text()).toContain('kanban LEGACY')
    expect(hint.text()).toContain('archivé')
    expect(hint.text()).toContain('réactivez-le')
  })

  it('keeps the suggestions of the last text typed', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await type(wrapper, 'Kan')
    await type(wrapper, 'Web')
    await settle()

    expect(suggestions(wrapper)).toEqual(['Website'])
  })
})
