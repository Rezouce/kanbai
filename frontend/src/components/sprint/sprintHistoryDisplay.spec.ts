import { describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import ClosedSprintView from './ClosedSprintView.vue'
import MeetingReportView from './MeetingReportView.vue'
import SprintClosingPreparation from './SprintClosingPreparation.vue'
import TaskHistory from '../task/TaskHistory.vue'
import TaskDetail from '../task/TaskDetail.vue'
import type { MeetingReport } from '../../api/sprints'
import { meetingReport, meetingRow } from '../../testing/fakeClosedSprintBackend'

/**
 * TASK 171: the sprint and history screens show no raw code and no ISO date.
 *
 * - Statuses (status at start/end, expected status, closing status) read in the product vocabulary
 *   (To do, In progress, Done, Not planned); closing violations read in French.
 * - Dates (sprint period, closing comment, archive, blockage and unblocking) read in local time,
 *   Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' }).
 * - ClosedSprintView: expected status [data-testid="item-expected-status-<taskId>"], author and date
 *   of the closing comment inside [data-testid="item-closing-comment-<taskId>"].
 * - TaskHistory: all in French; per participation planned [history-planned-<sprintId>], done
 *   [history-done-<sprintId>], remaining [history-remaining-<sprintId>], initial and revised totals,
 *   expected status [history-expected-status-<sprintId>] and type at entry [history-type-<sprintId>].
 */

const ISO = /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/
/** Raw codes: snake_case identifiers and the lowercase single-word statuses. */
const RAW_CODE = /\b[a-z]+_[a-z_]+\b|\b(todo|done|blocked)\b/
const local = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' })
const fr = (iso: string) => local.format(new Date(iso))

const normalized = (text: string) => text.replace(/\s+/g, ' ').trim()

function expectNoRawValue(wrapper: VueWrapper): void {
  const text = wrapper.text()
  expect(text).not.toMatch(ISO)
  expect(text).not.toMatch(RAW_CODE)
}

const doc = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })
const alice = { id: 1, name: 'Alice', avatar: null }
const bob = { id: 2, name: 'Bob', avatar: null }

const STARTED = '2026-10-13T12:00:00.000+00:00'
const ENDED = '2026-10-27T12:00:00.000+00:00'
const COMMENTED = '2026-10-26T15:30:00.000+00:00'
const ARCHIVED = '2026-10-28T09:15:00.000+00:00'
const BLOCKED = '2026-10-14T07:45:00.000+00:00'
const UNBLOCKED = '2026-10-15T16:20:00.000+00:00'

const occurrence = (id: number, overrides: Record<string, unknown> = {}) => ({
  id,
  addedAfterStart: false,
  addedAt: STARTED,
  statusAtStart: 'todo' as string | null,
  statusAtEnd: 'in_progress' as string | null,
  plannedStoryPoints: 3 as number | null,
  initialTotalStoryPoints: 5,
  expectedStatus: 'done',
  typeAtEntry: { id: 7, name: 'Bugfix' },
  doneStoryPoints: 2 as number | null,
  revisedRemainingStoryPoints: 4 as number | null,
  revisedTotalStoryPoints: 6 as number | null,
  ...overrides,
})

const closingComment = { id: 4, content: doc('Plus long que prévu'), author: bob, createdAt: COMMENTED, updatedAt: null, attachments: [] }

describe('SprintClosingPreparation without raw code (TASK 171)', () => {
  const item = (id: number, status: string) => ({
    id,
    title: `Tâche ${id}`,
    assignees: [],
    status,
    plannedStoryPoints: 3,
    initialTotalStoryPoints: 5,
  })

  it('shows the statuses and the violations in French', () => {
    const wrapper = mount(SprintClosingPreparation, {
      props: {
        items: [item(1, 'in_progress'), item(2, 'done'), item(3, 'todo')],
        checks: [
          { taskId: 1, violations: ['comment_required'], storyPointsModified: true, revisedTotalStoryPoints: 8 },
          { taskId: 2, violations: ['remaining_story_points_not_zero'], storyPointsModified: false, revisedTotalStoryPoints: null },
          { taskId: 3, violations: [], storyPointsModified: false, revisedTotalStoryPoints: null },
        ],
      },
    })

    expect(normalized(wrapper.get('[data-testid="closing-status-1"]').text())).toBe('In progress')
    expect(normalized(wrapper.get('[data-testid="closing-status-2"]').text())).toBe('Done')
    expect(normalized(wrapper.get('[data-testid="closing-status-3"]').text())).toBe('To do')
    expect(normalized(wrapper.get('[data-testid="closing-violation-1"]').text())).toBe(
      'Un commentaire est obligatoire quand les story points changent.',
    )
    expectNoRawValue(wrapper)
  })
})

describe('ClosedSprintView without raw code (TASK 171)', () => {
  const sprint = {
    id: 9,
    number: 2,
    name: 'Sprint 2 - Core',
    team: { id: 3, name: 'Core', archived: false },
    startedAt: STARTED,
    endedAt: ENDED,
    items: [
      {
        task: { id: 5, title: 'Connexion', status: 'done' },
        atClosing: { title: 'Connexion', project: { id: 30, name: 'Kanbai' }, assignees: [] },
        archive: { archivedAt: ARCHIVED, archivedBy: alice, comment: 'Plus utile' },
        occurrence: occurrence(50),
        closingComment,
      },
      {
        task: { id: 6, title: 'Ajoutée', status: 'todo' },
        atClosing: { title: 'Ajoutée', project: { id: 30, name: 'Kanbai' }, assignees: [] },
        archive: null,
        occurrence: occurrence(60, { addedAfterStart: true, statusAtStart: null, statusAtEnd: 'todo', plannedStoryPoints: null, expectedStatus: 'not_planned' }),
        closingComment: null,
      },
    ],
  }
  const render = () => mount(ClosedSprintView, { props: { sprint: sprint as never } })

  it('shows the sprint period in local time', () => {
    expect(normalized(render().get('[data-testid="closed-sprint"]').text())).toContain(`${fr(STARTED)} - ${fr(ENDED)}`)
  })

  it('shows the statuses and the expected status in the product vocabulary', () => {
    const wrapper = render()

    expect(normalized(wrapper.get('[data-testid="item-status-start-5"]').text())).toBe('Début : To do')
    expect(normalized(wrapper.get('[data-testid="item-status-end-5"]').text())).toBe('Fin : In progress')
    expect(normalized(wrapper.get('[data-testid="item-expected-status-5"]').text())).toBe('Statut attendu : Done')
    expect(normalized(wrapper.get('[data-testid="item-status-start-6"]').text())).toBe('Début : -')
    expect(normalized(wrapper.get('[data-testid="item-expected-status-6"]').text())).toBe('Statut attendu : Not planned')
  })

  it('shows the author and the date of the closing comment', () => {
    const comment = normalized(render().get('[data-testid="item-closing-comment-5"]').text())

    expect(comment).toContain('Bob')
    expect(comment).toContain(fr(COMMENTED))
    expect(comment).toContain('Plus long que prévu')
  })

  it('shows no raw code and no ISO date', () => {
    expectNoRawValue(render())
  })
})

describe('MeetingReportView without ISO date (TASK 171)', () => {
  it('shows the period of a closed sprint in local time', () => {
    const report = meetingReport(12, [meetingRow(101)], { startedAt: STARTED, endedAt: ENDED }) as unknown as MeetingReport
    const wrapper = mount(MeetingReportView, { props: { report } })

    expect(normalized(wrapper.text())).toContain(`${fr(STARTED)} - ${fr(ENDED)}`)
    expectNoRawValue(wrapper)
  })

  it('shows the period of an active sprint in local time', () => {
    const report = meetingReport(12, [meetingRow(101)], { startedAt: STARTED, endedAt: null }) as unknown as MeetingReport
    const wrapper = mount(MeetingReportView, { props: { report } })

    expect(normalized(wrapper.text())).toContain(`${fr(STARTED)} - en cours`)
    expect(wrapper.text()).not.toMatch(ISO)
  })
})

describe('TaskHistory in French and complete (TASK 171)', () => {
  const blockage = { id: 11, comment: "En attente de l'API", blockedAt: BLOCKED, blockedBy: alice, unblockedAt: UNBLOCKED, unblockedBy: bob }
  const open = { id: 12, comment: 'Toujours bloquée', blockedAt: BLOCKED, blockedBy: alice, unblockedAt: null, unblockedBy: null }
  const sprintOf = (id: number, endedAt: string | null) => ({
    id,
    number: id,
    name: `Sprint ${id}`,
    team: { id: 3, name: 'Core', archived: false },
    startedAt: STARTED,
    endedAt,
  })
  const history = {
    task: { id: 7, title: 'Ma tâche', status: 'in_progress' },
    archive: { archivedAt: ARCHIVED, archivedBy: alice, comment: 'Plus utile' },
    sprints: [
      { sprint: sprintOf(5, ENDED), occurrence: occurrence(50), closingComment, blockages: [blockage] },
      {
        sprint: sprintOf(8, null),
        occurrence: occurrence(80, {
          addedAfterStart: true,
          statusAtStart: null,
          statusAtEnd: null,
          plannedStoryPoints: null,
          expectedStatus: 'not_planned',
          typeAtEntry: { id: 2, name: 'Feature' },
          doneStoryPoints: null,
          revisedRemainingStoryPoints: null,
          revisedTotalStoryPoints: null,
        }),
        closingComment: null,
        blockages: [],
      },
    ],
    blockages: [blockage, open],
  }
  const render = () => mount(TaskHistory, { props: { history: history as never } })
  const field = (wrapper: VueWrapper, testId: string) => normalized(wrapper.get(`[data-testid="${testId}"]`).text())

  it('shows, for each sprint, planned, done, remaining, initial and revised totals', () => {
    const wrapper = render()

    expect(field(wrapper, 'history-planned-5')).toBe('Prévus : 3')
    expect(field(wrapper, 'history-done-5')).toBe('Réalisés : 2')
    expect(field(wrapper, 'history-remaining-5')).toBe('Restants : 4')
    expect(field(wrapper, 'history-initial-5')).toBe('Total initial : 5')
    expect(field(wrapper, 'history-revised-5')).toBe('Total révisé : 6')
    expect(field(wrapper, 'history-planned-8')).toBe('Prévus : -')
    expect(field(wrapper, 'history-done-8')).toBe('Réalisés : -')
    expect(field(wrapper, 'history-remaining-8')).toBe('Restants : -')
    expect(field(wrapper, 'history-revised-8')).toBe('Total révisé : -')
  })

  it('shows the statuses, the expected status and the type at entry in French', () => {
    const wrapper = render()

    expect(field(wrapper, 'history-status-start-5')).toBe('Début : To do')
    expect(field(wrapper, 'history-status-end-5')).toBe('Fin : In progress')
    expect(field(wrapper, 'history-expected-status-5')).toBe('Statut attendu : Done')
    expect(field(wrapper, 'history-expected-status-8')).toBe('Statut attendu : Not planned')
    expect(field(wrapper, 'history-type-5')).toBe("Type à l'entrée : Bugfix")
    expect(field(wrapper, 'history-type-8')).toBe("Type à l'entrée : Feature")
    expect(field(wrapper, 'history-active-8')).toBe('En cours')
  })

  it('shows the dates in local time', () => {
    const wrapper = render()

    expect(normalized(wrapper.get('[data-testid="task-history-sprint-5"]').text())).toContain(`${fr(STARTED)} - ${fr(ENDED)}`)
    expect(field(wrapper, 'task-history-archived')).toContain(fr(ARCHIVED))
    const row = field(wrapper, 'task-history-blockage-11')
    // DeveloperBadge renders the initials before the name ("AAlice").
    expect(row).toMatch(new RegExp(`Bloquée par A?Alice le ${fr(BLOCKED)}`))
    expect(field(wrapper, 'blockage-unblocked-11')).toMatch(new RegExp(`^Débloquée par B?Bob le ${fr(UNBLOCKED)}$`))
  })

  it('is entirely in French', () => {
    const wrapper = render()
    const text = normalized(wrapper.text())

    expect(text).toContain('Blocages')
    for (const english of [/\bRunning\b/, /\bBlockages\b/, /\bBlocked by\b/, /\bUnblocked\b/, /\bStart:/, /\bEnd:/, /\bInitial:/, /\bRevised:/, /\bType:/]) {
      expect(text).not.toMatch(english)
    }
    expectNoRawValue(wrapper)
  })

  it('says in French that the task took part in no sprint', () => {
    const wrapper = mount(TaskHistory, { props: { history: { ...history, archive: null, sprints: [], blockages: [] } as never } })

    expect(field(wrapper, 'task-history-empty')).toBe("Cette tâche n'a participé à aucun sprint.")
  })
})

describe('TaskDetail blockage dates (TASK 171)', () => {
  const detail = {
    id: 7,
    title: 'Ma tâche',
    description: null,
    dod: null,
    project: { id: 30, name: 'Kanbai' },
    team: { id: 1, name: 'Core' },
    type: { id: 50, name: 'Feature' },
    storyPoints: 3,
    status: 'in_progress',
    backlogPosition: 0,
    blocked: true,
    readyForWork: true,
    approvalCount: 0,
    requiredApprovals: 2,
    creator: alice,
    assignees: [],
    createdAt: STARTED,
    updatedAt: STARTED,
    approvals: [],
    comments: [],
    attachments: [],
    blockages: [
      { id: 11, comment: "En attente de l'API", blockedAt: BLOCKED, blockedBy: alice, unblockedAt: UNBLOCKED, unblockedBy: bob },
      { id: 12, comment: 'Toujours bloquée', blockedAt: BLOCKED, blockedBy: alice, unblockedAt: null, unblockedBy: null },
    ],
    actions: {
      edit: false,
      statusTargets: [],
      assign: false,
      approve: false,
      withdrawApproval: false,
      block: false,
      unblock: false,
      changeTeam: false,
      delete: false,
      attachments: false,
    },
  }
  const history = { task: { id: 7, title: 'Ma tâche', status: 'in_progress' }, archive: null, sprints: [], blockages: [] }

  it('shows the blocking and unblocking dates in local time', () => {
    const wrapper = mount(TaskDetail, { props: { detail: detail as never, history: history as never } })
    const blockages = wrapper.get('[data-testid="task-detail-blockages"]')

    expect(normalized(wrapper.get('[data-testid="task-detail-blockage-11"]').text())).toContain(fr(BLOCKED))
    // DeveloperBadge renders the initials before the name ("BBob").
    expect(normalized(wrapper.get('[data-testid="task-detail-blockage-unblocked-11"]').text())).toMatch(
      new RegExp(`^Débloquée le ${fr(UNBLOCKED)} par B?Bob$`),
    )
    expect(blockages.text()).not.toMatch(ISO)
  })
})
