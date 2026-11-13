import { readdirSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import SprintStartValidation from './SprintStartValidation.vue'
import SprintPreparation from './SprintPreparation.vue'
import MeetingReportView from './MeetingReportView.vue'
import type { MeetingReport } from '../../api/sprints'
import { meetingReport, meetingRow } from '../../testing/fakeClosedSprintBackend'

/**
 * TASK 112: the sprint and meeting screens are in French, like the task filters (TaskFilterBar.vue).
 *
 * - Every visible label of SprintStartValidation.vue, SprintPreparation.vue and MeetingReportView.vue
 *   is French (expected labels below, ordinary spaces before ":" as in the rest of the interface).
 * - The meeting view headers are the TASK 058 columns, in French and in the same order.
 * - No known English label is left in the templates or strings of frontend/src/components/sprint/*.vue
 *   (code comments excluded).
 * - The product vocabulary of Kanbai.md is kept as is, as in TaskFilterBar.vue and TaskDetail.vue:
 *   the statuses (To do, In progress, Done, Not planned, Blocked), the Ready for work tag and
 *   "story points".
 * - Technical identifiers do not change: data-testid, data-violation and data-kind values, the
 *   violation keys, the API keys and the emitted events.
 */

/** Known English labels of the sprint folder before TASK 112 (visible text only). */
const ENGLISH_LABELS: RegExp[] = [
  /\bStart anyway\b/,
  /\bContinue anyway\b/,
  /\bStart the sprint\b/,
  /\bThese tasks have no story points\b/,
  /\bcannot enter the sprint\b/,
  /\bNot Ready for work\b/,
  /\bis not Ready for work\b/,
  /\bPlanned:/,
  />\s*Planned\s*</,
  /\bPlanned total\b/,
  /\bEstimate:/,
  /\bMust not\b/,
  /\bare required\b/,
  /\bmust be\b/,
  /\bdeviates by\b/,
  /\baverage capacity\b/,
  /\bProject\b/,
  /\bTitle\b/,
  /\bAssignees\b/,
  /\bStatus at (start|end)\b/,
  /\bExpected status\b/,
  /\bComments?\b/,
  /\bInitial total\b/,
  /\bRevised total\b/,
  /\bRemaining\b/,
  /\bInitial:/,
  /\bRevised:/,
  /\bStart:/,
  /\bEnd:/,
  /\bDone:/,
  // A status cell may read "Done" (product vocabulary); a column header or a field label may not.
  /<th>\s*Done\s*<\/th>/,
  /<label>\s*Done\b/,
  /\bArchived\b/,
  /\bCapacity of the last sprints\b/,
  /\bCheck the sprint\b/,
  /\bSelect a team\b/,
  /\bMy teams\b/,
  /\bOther teams\b/,
  /\bsprint in progress\b/,
  /\bcannot bound\b/,
  /\bSelect at least\b/,
  /\bContinue\b/,
  /\bBack\b/,
]

/** Comments are not visible: HTML, block and line comments are removed before the search. */
function withoutComments(source: string): string {
  return source
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/(^|[^:'"`])\/\/.*$/gm, '$1')
}

function englishLabelsIn(text: string): string[] {
  return ENGLISH_LABELS.filter((label) => label.test(text)).map(String)
}

function normalized(text: string): string {
  return text.replace(/\s+/g, ' ').trim()
}

function labelOf(wrapper: VueWrapper, testId: string): string {
  const label = wrapper.get(`[data-testid="${testId}"]`).element.closest('label')
  expect(label, `label of ${testId}`).not.toBeNull()
  return normalized(label!.textContent ?? '')
}

// Resolved from the working directory (frontend/, where vitest runs): import.meta.url is not a file URL under jsdom.
const SPRINT_DIR = resolve(process.cwd(), 'src/components/sprint')

function testIdsOf(file: string): string[] {
  const source = readFileSync(join(SPRINT_DIR, file), 'utf-8')
  return [...source.matchAll(/(?:data-testid|test-id)="([^"]*)"/g)].map((match) => match[1])
}

describe('SprintStartValidation in French (TASK 112)', () => {
  // TASK 138: the violations and the missing story points warning come from the server.
  type StartItem = {
    id: number
    title: string
    plannedStoryPoints: number | null
    violation: 'not_ready_for_work' | 'missing_required_story_points' | null
    missingStoryPointsWarning: boolean
  }
  const startItem = (id: number, overrides: Partial<StartItem> = {}): StartItem => ({
    id,
    title: `Tâche ${id}`,
    plannedStoryPoints: 3,
    violation: null,
    missingStoryPointsWarning: false,
    ...overrides,
  })

  const items = [
    startItem(1),
    startItem(2, { violation: 'not_ready_for_work' }),
    startItem(3, { plannedStoryPoints: null, violation: 'missing_required_story_points' }),
    startItem(4, { plannedStoryPoints: null, missingStoryPointsWarning: true }),
  ]

  it('shows its labels and messages in French', () => {
    const wrapper = mount(SprintStartValidation, { props: { items } })

    expect(normalized(wrapper.get('[data-testid="start-item-1"]').text())).toContain('Prévus : 3')
    expect(normalized(wrapper.get('[data-testid="start-item-3"]').text())).toContain('Prévus : -')
    expect(normalized(wrapper.get('[data-testid="start-violation-2"]').text())).toBe(
      'Pas Ready for work : ne peut pas entrer dans le sprint.',
    )
    expect(normalized(wrapper.get('[data-testid="start-violation-3"]').text())).toBe(
      'Story points obligatoires : ne peut pas entrer dans le sprint.',
    )
    const warning = wrapper.get('[data-testid="sprint-missing-sp-warning"]')
    expect(normalized(warning.get('p').text())).toBe("Ces tâches n'ont pas de story points :")
    expect(labelOf(wrapper, 'sprint-missing-sp-confirm')).toBe('Démarrer quand même')
    expect(normalized(wrapper.get('[data-testid="sprint-start-back"]').text())).toBe('Retour')
    expect(normalized(wrapper.get('[data-testid="sprint-start"]').text())).toBe('Démarrer le sprint')
  })

  it('shows no English label', () => {
    const wrapper = mount(SprintStartValidation, { props: { items } })

    expect(englishLabelsIn(wrapper.html())).toEqual([])
  })

  it('keeps its technical identifiers', () => {
    const wrapper = mount(SprintStartValidation, { props: { items } })

    expect(wrapper.get('[data-testid="start-violation-2"]').attributes('data-violation')).toBe('not_ready_for_work')
    expect(wrapper.get('[data-testid="start-violation-3"]').attributes('data-violation')).toBe(
      'missing_required_story_points',
    )
    expect(testIdsOf('SprintStartValidation.vue')).toEqual(
      expect.arrayContaining([
        '`start-item-${item.id}`',
        '`start-violation-${item.id}`',
        'sprint-missing-sp-warning',
        'sprint-missing-sp-confirm',
        'sprint-start-back',
        'sprint-start',
      ]),
    )
  })
})

describe('SprintPreparation in French (TASK 112)', () => {
  // TASK 175: the planned values and their violations come from the server (sprint-preparation).
  const items = [
    { id: 1, title: 'Un', estimatedStoryPoints: 5, plannedStoryPoints: 5, violation: null },
    { id: 2, title: 'Deux', estimatedStoryPoints: 6, plannedStoryPoints: 6, violation: null },
    { id: 3, title: 'Trois', estimatedStoryPoints: 2, plannedStoryPoints: 2, violation: null },
  ]

  async function withViolations(): Promise<VueWrapper> {
    return mount(SprintPreparation, {
      props: {
        items: [
          { ...items[0], plannedStoryPoints: -1, violation: 'negative' as const },
          { ...items[1], plannedStoryPoints: null, violation: 'missing' as const },
          { ...items[2], plannedStoryPoints: 4, violation: 'exceeds_estimate' as const },
        ],
        total: 3,
      },
    })
  }

  function withCapacityWarning(): VueWrapper {
    // Planned total 11 (5 + 6) against an average of 5: the server warns (TASK 138: capacity prop).
    return mount(SprintPreparation, {
      props: {
        items: items.slice(0, 2),
        total: 11,
        capacity: { averageDoneStoryPoints: 5, deviationPercent: 120, thresholdPercent: 10, warning: true },
      },
    })
  }

  it('shows its labels and validation messages in French', async () => {
    const wrapper = await withViolations()

    expect(normalized(wrapper.get('[data-testid="estimated-1"]').text())).toBe('Estimation : 5')
    expect(normalized(wrapper.get('[data-testid="planned-error-1"]').text())).toBe('Ne doit pas être négatif.')
    expect(normalized(wrapper.get('[data-testid="planned-error-2"]').text())).toBe('Story points obligatoires.')
    expect(normalized(wrapper.get('[data-testid="planned-error-3"]').text())).toBe("Ne doit pas dépasser l'estimation.")
    expect(normalized(wrapper.get('[data-testid="sprint-planned-total"]').text())).toBe('Total prévu : 3')
    expect(normalized(wrapper.get('[data-testid="sprint-preparation-back"]').text())).toBe('Retour')
    expect(normalized(wrapper.get('[data-testid="sprint-preparation-continue"]').text())).toBe('Continuer')
  })

  it('announces the capacity deviation in French', () => {
    const wrapper = withCapacityWarning()

    expect(normalized(wrapper.get('[data-testid="sprint-planned-total"]').text())).toBe('Total prévu : 11')
    expect(normalized(wrapper.get('[data-testid="sprint-capacity-warning"] p').text())).toBe(
      "Le total prévu (11) s'écarte de plus de 10 % de la capacité moyenne des derniers sprints (5).",
    )
    expect(labelOf(wrapper, 'sprint-capacity-confirm')).toBe('Continuer quand même')
  })

  it('shows no English label', async () => {
    expect(englishLabelsIn((await withViolations()).html())).toEqual([])
    expect(englishLabelsIn(withCapacityWarning().html())).toEqual([])
  })

  it('keeps its technical identifiers', async () => {
    const wrapper = await withViolations()

    expect(wrapper.get('[data-testid="planned-error-1"]').attributes('data-violation')).toBe('negative')
    expect(wrapper.get('[data-testid="planned-error-2"]').attributes('data-violation')).toBe('missing')
    expect(wrapper.get('[data-testid="planned-error-3"]').attributes('data-violation')).toBe('exceeds_estimate')
    expect(testIdsOf('SprintPreparation.vue')).toEqual(
      expect.arrayContaining([
        '`sprint-prep-${item.id}`',
        '`estimated-${item.id}`',
        '`planned-${item.id}`',
        '`planned-error-${item.id}`',
        'sprint-planned-total',
        'sprint-capacity-warning',
        'sprint-capacity-confirm',
        'sprint-preparation-back',
        'sprint-preparation-continue',
      ]),
    )
  })
})

describe('MeetingReportView in French (TASK 112)', () => {
  /** TASK 058 columns, in order. */
  const FRENCH_HEADERS = [
    'Projet',
    'Titre',
    'Type',
    'Assignés',
    'Statut au début du sprint',
    'Statut à la fin du sprint',
    'Statut attendu',
    'Commentaires',
    'Story points prévus',
    'Total initial',
    'Story points réalisés',
    'Story points restants',
    'Total révisé',
  ]

  const alice = { id: 1, name: 'Alice', avatar: null }
  const report = meetingReport(
    12,
    [
      meetingRow(101, {
        title: 'Tâche bloquée',
        statusAtStart: 'todo',
        statusAtEnd: 'in_progress',
        expectedStatus: 'done',
        storyPoints: { planned: 2, initialTotal: 5, done: 1, revisedRemaining: 6, revisedTotal: 7 },
        comments: [
          { kind: 'blockage', text: "En attente de l'API", author: alice, at: '2026-10-15T08:00:00.000+00:00' },
          { kind: 'closing', text: 'Périmètre élargi', author: alice, at: '2026-10-27T08:00:00.000+00:00' },
        ],
      }),
      meetingRow(102, {
        title: 'Tâche supprimée',
        addedAfterStart: true,
        statusAtStart: 'not_planned',
        statusAtEnd: 'todo',
        expectedStatus: 'not_planned',
        comments: [{ kind: 'archive', text: 'Plus utile', author: alice, at: '2026-10-29T08:00:00.000+00:00' }],
      }),
    ],
    { name: 'Sprint 12 - Release' },
  ) as unknown as MeetingReport

  const render = () => mount(MeetingReportView, { props: { report } })

  it('shows the TASK 058 columns in French, in order', () => {
    const wrapper = render()

    expect(wrapper.findAll('thead th').map((th) => normalized(th.text()))).toEqual(FRENCH_HEADERS)
  })

  it('labels the comment kinds in French and keeps data-kind', () => {
    const wrapper = render()

    const kinds = wrapper.findAll('[data-kind]')
    expect(kinds.map((comment) => comment.attributes('data-kind'))).toEqual(['blockage', 'closing', 'archive'])
    expect(normalized(wrapper.get('[data-kind="blockage"] strong').text())).toBe('Blocage')
    expect(normalized(wrapper.get('[data-kind="closing"] strong').text())).toBe('Clôture')
    expect(normalized(wrapper.get('[data-kind="archive"] strong').text())).toBe('Archivage')
    expect(wrapper.text()).not.toMatch(/\b(blockage|closing|archive)\b/)
  })

  it('shows no English label and keeps the product statuses', () => {
    const wrapper = render()

    expect(englishLabelsIn(wrapper.html())).toEqual([])
    const row = normalized(wrapper.get('[data-testid="meeting-row-102"]').text())
    expect(row).toContain('Not planned')
    expect(row).toContain('To do')
  })

  it('keeps its technical identifiers', () => {
    expect(testIdsOf('MeetingReportView.vue')).toEqual(
      expect.arrayContaining(['meeting-report', 'meeting-report-name', '`meeting-row-${row.id}`']),
    )
  })
})

describe('frontend/src/components/sprint has no English label left (TASK 112)', () => {
  const files = readdirSync(SPRINT_DIR).filter((file) => file.endsWith('.vue'))

  it('finds the sprint components', () => {
    expect(files).toEqual(
      expect.arrayContaining([
        'ClosedSprintView.vue',
        'MeetingReportView.vue',
        'SprintCapacityHistory.vue',
        'SprintClosingPreparation.vue',
        'SprintPreparation.vue',
        'SprintStartValidation.vue',
        'SprintTaskSelection.vue',
        'SprintTeamSelect.vue',
      ]),
    )
  })

  it.each(files)('%s has no English label', (file) => {
    const source = withoutComments(readFileSync(join(SPRINT_DIR, file), 'utf-8'))

    expect(englishLabelsIn(source)).toEqual([])
  })

  it('keeps the data-testid of every sprint component', () => {
    const expected: Record<string, string[]> = {
      'ClosedSprintView.vue': [
        'closed-sprint',
        'closed-sprint-name',
        '`closed-sprint-item-${item.task.id}`',
        '`item-status-start-${item.task.id}`',
        '`item-status-end-${item.task.id}`',
        '`item-planned-${item.task.id}`',
        '`item-initial-${item.task.id}`',
        '`item-revised-${item.task.id}`',
        '`item-done-${item.task.id}`',
        '`item-remaining-${item.task.id}`',
        '`item-not-planned-${item.task.id}`',
        '`item-archived-${item.task.id}`',
        '`item-closing-comment-${item.task.id}`',
      ],
      'SprintCapacityHistory.vue': [
        'sprint-capacity-history',
        '`capacity-sprint-${sprint.id}`',
        '`capacity-done-${sprint.id}`',
        '`capacity-not-planned-${sprint.id}`',
      ],
      'SprintClosingPreparation.vue': [
        '`closing-item-${item.id}`',
        '`closing-status-${item.id}`',
        '`closing-planned-${item.id}`',
        '`closing-initial-${item.id}`',
        '`closing-done-${item.id}`',
        '`closing-remaining-${item.id}`',
        '`closing-revised-${item.id}`',
        '`closing-comment-${item.id}`',
        '`closing-violation-${item.id}`',
        'sprint-closing-back',
        'sprint-closing-submit',
      ],
      'SprintTaskSelection.vue': [
        '`sprint-task-${item.id}`',
        '`move-up-${item.id}`',
        '`move-down-${item.id}`',
        'sprint-selection-bound-error',
        'sprint-selection-continue',
      ],
      'SprintTeamSelect.vue': ['sprint-team-select'],
    }
    for (const [file, testIds] of Object.entries(expected)) {
      expect(testIdsOf(file), file).toEqual(expect.arrayContaining(testIds))
    }
  })
})
