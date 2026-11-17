import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import TaskDetail from '../task/TaskDetail.vue'
import TaskContentEditor from '../task/TaskContentEditor.vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'
import SprintTaskSelection from '../sprint/SprintTaskSelection.vue'
import { BLOCKED_LABEL, READY_FOR_WORK_LABEL } from './frenchDisplay'

/**
 * TASK 188: the labels still in English are translated (Kanbai.md §14, French interface). The
 * status names (To do, In progress, Done, Blocked as a status) stay those of the specification.
 *
 * - frenchDisplay.ts exports the badge labels READY_FOR_WORK_LABEL (« Prête pour le travail ») and
 *   BLOCKED_LABEL (« Bloquée »), used by the task detail, the Kanban cards, the sprint selection
 *   and the backlog rows.
 * - Task detail (TaskDetail.vue): headings Statut, Projet, Équipe, Type, Story points,
 *   Description, « Définition de terminé (DoD) », Assignés, Approbations, Blocages, Pièces
 *   jointes, Actions; buttons « Modifier », « Changer d'équipe », « Passer en <status> ».
 * - Task edition (TaskContentEditor.vue): « Enregistrer », « Annuler », « Définition de terminé (DoD) ».
 * - Rich text toolbar (RichTextEditor.vue): French tooltips (title) and button texts.
 */

const alice = { id: 1, name: 'Alice', avatar: null }
const doc = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

const detail = (overrides: Record<string, unknown> = {}) => ({
  id: 7,
  title: 'Detail task',
  description: doc('Users cannot log in'),
  dod: doc('Login works'),
  project: { id: 3, name: 'Kanbai project' },
  team: { id: 4, name: 'Core squad' },
  type: { id: 5, name: 'Feature' },
  storyPoints: 5,
  version: 1,
  status: 'todo',
  backlogPosition: 0,
  blocked: false,
  readyForWork: true,
  approvalCount: 0,
  requiredApprovals: 2,
  creator: alice,
  assignees: [],
  createdAt: '2026-10-01T08:00:00.000+00:00',
  updatedAt: '2026-10-02T08:00:00.000+00:00',
  approvals: [],
  comments: [],
  attachments: [],
  blockages: [],
  actions: {
    edit: true,
    statusTargets: ['in_progress'],
    assign: false,
    approve: false,
    withdrawApproval: false,
    block: false,
    unblock: false,
    changeTeam: true,
    delete: false,
    attachments: false,
  },
  ...overrides,
})

const history = () => ({ task: { id: 7, title: 'Detail task' }, archive: null, sprints: [], blockages: [] })

const mounted: VueWrapper[] = []

beforeEach(() => {
  // Components that load reference data (projects...) get an empty answer.
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response('[]', { status: 200, headers: { 'Content-Type': 'application/json' } })),
  )
})

afterEach(() => {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.unstubAllGlobals()
})

async function mountDetail(overrides: Record<string, unknown> = {}): Promise<VueWrapper> {
  const wrapper = mount(TaskDetail, { props: { detail: detail(overrides) as never, history: history() as never } }) as unknown as VueWrapper
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

const ENGLISH_DETAIL_LABELS = [
  'Status',
  'Project',
  'Team',
  'Definition of done',
  'Assignees',
  'Approvals',
  'Blockages',
  'Attachments',
  'Edit',
  'Change team',
  'Move to',
  'Ready for work',
]

describe('badge labels (TASK 188)', () => {
  it('are French', () => {
    expect(READY_FOR_WORK_LABEL).toBe('Prête pour le travail')
    expect(BLOCKED_LABEL).toBe('Bloquée')
  })
})

describe('TaskDetail: French labels (TASK 188)', () => {
  it('shows French headings', async () => {
    const wrapper = await mountDetail()

    expect(wrapper.findAll('dt').map((dt) => dt.text().trim())).toEqual(['Statut', 'Projet', 'Équipe', 'Type', 'Story points'])
    const headings = wrapper.findAll('h3').map((h) => h.text().trim())
    for (const heading of ['Description', 'Définition de terminé (DoD)', 'Assignés', 'Approbations', 'Blocages', 'Pièces jointes', 'Commentaires', 'Actions']) {
      expect(headings).toContain(heading)
    }
  })

  it('shows French buttons', async () => {
    const wrapper = await mountDetail()

    expect(wrapper.get('[data-testid="action-edit"]').text().trim()).toBe('Modifier')
    expect(wrapper.get('[data-testid="action-change-team"]').text().trim()).toBe("Changer d'équipe")
    // The status name stays the one of the specification.
    expect(wrapper.get('[data-testid="action-status-in_progress"]').text().trim()).toBe('Passer en In progress')
  })

  it('shows the French badges, the status name staying Blocked', async () => {
    const ready = await mountDetail()
    expect(ready.get('[data-testid="task-detail-ready"]').text().trim()).toBe('Prête pour le travail')

    const blocked = await mountDetail({ blocked: true, readyForWork: false })
    expect(blocked.get('[data-testid="task-detail-blocked"]').text().trim()).toBe('Bloquée')
    expect(blocked.get('[data-testid="task-detail-status"]').text().trim()).toBe('Blocked')
  })

  it('leaves no English label', async () => {
    const wrapper = await mountDetail()
    const text = wrapper.get('[data-testid="task-detail"]').text()

    for (const label of ENGLISH_DETAIL_LABELS) {
      expect(text, label).not.toContain(label)
    }
  })
})

describe('TaskContentEditor: French labels (TASK 188)', () => {
  it('shows French buttons and headings', async () => {
    const wrapper = mount(TaskContentEditor, { props: { task: detail() as never }, attachTo: document.body }) as unknown as VueWrapper
    mounted.push(wrapper)
    await flushPromises()
    await nextTick()

    expect(wrapper.get('[data-testid="task-edit-save"]').text().trim()).toBe('Enregistrer')
    expect(wrapper.get('[data-testid="task-edit-cancel"]').text().trim()).toBe('Annuler')
    expect(wrapper.findAll('h3').map((h) => h.text().trim())).toContain('Définition de terminé (DoD)')
    expect(wrapper.text()).not.toContain('Definition of done')
  })
})

describe('RichTextEditor: French toolbar (TASK 188)', () => {
  const TOOLTIPS: Record<string, string> = {
    'rt-bold': 'Gras',
    'rt-italic': 'Italique',
    'rt-underline': 'Souligné',
    'rt-strike': 'Barré',
    'rt-code': 'Code en ligne',
    'rt-link': 'Lien',
    'rt-heading': 'Titre',
    'rt-heading-3': 'Sous-titre',
    'rt-bullet-list': 'Liste à puces',
    'rt-ordered-list': 'Liste numérotée',
    'rt-blockquote': 'Citation',
    'rt-code-block': 'Bloc de code',
    'rt-horizontal-rule': 'Ligne horizontale',
    'rt-image': 'Insérer une image',
    'rt-file': 'Joindre un fichier',
  }

  async function mountToolbar(): Promise<VueWrapper> {
    const wrapper = mount(RichTextEditor, {
      props: { modelValue: null, uploadAttachment: async () => null } as never,
      attachTo: document.body,
    }) as unknown as VueWrapper
    mounted.push(wrapper)
    await flushPromises()
    await nextTick()
    return wrapper
  }

  it('has French tooltips', async () => {
    const wrapper = await mountToolbar()

    for (const [testId, title] of Object.entries(TOOLTIPS)) {
      expect(wrapper.get(`[data-testid="${testId}"]`).attributes('title'), testId).toBe(title)
    }
  })

  it('has French button texts', async () => {
    const wrapper = await mountToolbar()

    expect(wrapper.get('[data-testid="rt-link"]').text().trim()).toBe('Lien')
    expect(wrapper.get('[data-testid="rt-bullet-list"]').text().trim()).toBe('• Liste')
    expect(wrapper.get('[data-testid="rt-ordered-list"]').text().trim()).toBe('1. Liste')
    expect(wrapper.get('[data-testid="rt-image"]').text().trim()).toBe('Image')
    expect(wrapper.get('[data-testid="rt-file"]').text().trim()).toBe('Fichier')
  })
})

describe('SprintTaskSelection: French badge (TASK 188)', () => {
  it('marks the Ready for work tasks in French', () => {
    const wrapper = mount(SprintTaskSelection, {
      props: {
        items: [
          { id: 1, title: 'One', readyForWork: true, status: 'todo' },
          { id: 2, title: 'Two', readyForWork: false, status: 'todo' },
        ],
      },
    })

    expect(wrapper.get('[data-testid="sprint-task-1"]').text()).toContain('Prête pour le travail')
    expect(wrapper.get('[data-testid="sprint-task-2"]').text()).not.toContain('Prête pour le travail')
    expect(wrapper.text()).not.toContain('Ready for work')
  })
})
