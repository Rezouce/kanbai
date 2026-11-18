import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import ProjectAutocomplete from './ProjectAutocomplete.vue'
import { installProjectBackend } from '../../testing/fakeProjectBackend'

/**
 * TASK 199: ProjectAutocomplete has a boolean prop `allowCreate` (true by default: the task
 * creation form, whose `projectName` may create a project). With `allowCreate` false (the task
 * editor: PATCH /api/tasks/{id} only takes an existing `projectId`, TASK 148):
 * - an unknown name never shows [data-testid="project-new-hint"] (no « sera créé »);
 * - instead [data-testid="project-unknown-hint"] says « Projet inconnu : choisissez un projet
 *   existant » as soon as the search for the typed text has answered;
 * - a known active project (case-insensitive) and an archived project show no unknown hint (the
 *   archived one keeps its own hint).
 */

const KANBAI = { id: 1, name: 'Kanbai', url: null, archived: false }
const LEGACY = { id: 3, name: 'Kanban legacy', url: null, archived: true }
const PROJECTS = [KANBAI, LEGACY]

function mountField(props: Record<string, unknown> = {}): VueWrapper {
  const wrapper: VueWrapper = mount(ProjectAutocomplete, {
    attachTo: document.body,
    props: {
      modelValue: '',
      'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }),
      ...props,
    },
  })
  return wrapper
}

async function typeAndSettle(wrapper: VueWrapper, text: string): Promise<void> {
  await wrapper.get('[data-testid="project-autocomplete-input"]').setValue(text)
  await new Promise((resolve) => setTimeout(resolve, 350))
  await flushPromises()
}

describe('ProjectAutocomplete: allowCreate (TASK 199)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('still announces the creation of an unknown project by default', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField()

    await typeAndSettle(wrapper, 'Brand new')

    expect(wrapper.get('[data-testid="project-new-hint"]').text()).toContain('Brand new')
    expect(wrapper.find('[data-testid="project-unknown-hint"]').exists()).toBe(false)
  })

  it('never announces a creation without allowCreate, and says the project is unknown', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField({ allowCreate: false })

    await typeAndSettle(wrapper, 'Brand new')

    expect(wrapper.find('[data-testid="project-new-hint"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('sera créé')
    expect(wrapper.get('[data-testid="project-unknown-hint"]').text()).toContain('Projet inconnu : choisissez un projet existant')
  })

  it('shows no unknown hint for an existing active project, nor for an archived one', async () => {
    installProjectBackend({ projects: PROJECTS })
    const wrapper = mountField({ allowCreate: false })

    await typeAndSettle(wrapper, 'kanbai')
    expect(wrapper.find('[data-testid="project-unknown-hint"]').exists()).toBe(false)

    await typeAndSettle(wrapper, 'Kanban legacy')
    expect(wrapper.find('[data-testid="project-unknown-hint"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="project-archived-hint"]').exists()).toBe(true)
  })
})
