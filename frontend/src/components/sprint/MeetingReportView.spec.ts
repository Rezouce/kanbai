import { describe, expect, it } from 'vitest'
import { mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import MeetingReportView from './MeetingReportView.vue'
import type { MeetingReport } from '../../api/sprints'
import { meetingReport, meetingRow } from '../../testing/fakeClosedSprintBackend'

/**
 * TASK 104: HTML meeting view of a closed sprint (MeetingReportView.vue, prop `report` = the JSON of
 * GET /api/sprints/{id}/meeting-report).
 *
 * DOM contract (inside data-testid="meeting-report"):
 * - `meeting-report-name`: the sprint name;
 * - one <table>, headers in this order (in French since TASK 112): Projet, Titre, Type, Assignés,
 *   Statut au début du sprint, Statut à la fin du sprint, Statut attendu, Commentaires,
 *   Story points prévus, Total initial, Story points réalisés, Story points restants,
 *   Total révisé; no DoD column and no DoD text anywhere;
 * - one row `meeting-row-<occurrenceId>` per row of the report, in the API order;
 * - statuses are labelled: todo -> "To do", in_progress -> "In progress", done -> "Done",
 *   not_planned -> "Not planned" (TASK 104: the API sends "not_planned" explicitly for the status at
 *   start and the expected status of an added task; the raw value is never shown); the expected
 *   status is never "Blocked", even for a blocked task;
 * - comments: one element per comment with data-kind="blockage" | "closing" | "archive", showing
 *   its text (and its author when there is one);
 * - story points: initial (Planned, Initial total) and revised (Done, Remaining, Revised total) in
 *   distinct cells, "-" when null.
 */

const HEADERS = [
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

const REPORT = meetingReport(
  12,
  [
    meetingRow(101, {
      project: { id: 30, name: 'Website' },
      title: 'Planned and finished',
      type: { id: 50, name: 'Feature' },
      assignees: [alice, { id: 2, name: 'Bob', avatar: null }],
      statusAtStart: 'todo',
      statusAtEnd: 'done',
      expectedStatus: 'done',
      storyPoints: { planned: 3, initialTotal: 3, done: 3, revisedRemaining: 0, revisedTotal: 3 },
    }),
    meetingRow(102, {
      title: 'Blocked and re-estimated',
      statusAtStart: 'in_progress',
      statusAtEnd: 'in_progress',
      expectedStatus: 'in_progress',
      storyPoints: { planned: 2, initialTotal: 5, done: 1, revisedRemaining: 6, revisedTotal: 7 },
      comments: [
        { kind: 'blockage', text: 'Waiting for the API', author: alice, at: '2026-10-15T08:00:00.000+00:00' },
        { kind: 'closing', text: 'Scope grew: 7 points now', author: alice, at: '2026-10-27T08:00:00.000+00:00' },
      ],
    }),
    meetingRow(103, {
      title: 'Added during the sprint',
      addedAfterStart: true,
      statusAtStart: 'not_planned',
      statusAtEnd: 'todo',
      expectedStatus: 'not_planned',
      storyPoints: { planned: null, initialTotal: 2, done: 0, revisedRemaining: 2, revisedTotal: 2 },
    }),
    meetingRow(104, {
      title: 'Deleted task',
      statusAtStart: 'todo',
      statusAtEnd: 'todo',
      expectedStatus: 'in_progress',
      storyPoints: { planned: 1, initialTotal: 4, done: null, revisedRemaining: null, revisedTotal: null },
      comments: [{ kind: 'archive', text: 'No longer needed', author: alice, at: '2026-10-29T08:00:00.000+00:00' }],
    }),
  ],
  { name: 'Sprint 12 - Release' },
) as unknown as MeetingReport

function render(report: MeetingReport = REPORT): VueWrapper {
  return mount(MeetingReportView, { props: { report } })
}

function headers(wrapper: VueWrapper): string[] {
  return wrapper.findAll('thead th').map((th) => th.text().trim())
}

function cell(wrapper: VueWrapper, rowId: number, header: string): DOMWrapper<Element> {
  const index = headers(wrapper).indexOf(header)
  expect(index, `column ${header}`).toBeGreaterThanOrEqual(0)
  return wrapper.get(`[data-testid="meeting-row-${rowId}"]`).findAll('td')[index]
}

describe('MeetingReportView (TASK 104)', () => {
  it('shows the selected sprint and the requested columns, one row per participation', () => {
    const wrapper = render()

    expect(wrapper.get('[data-testid="meeting-report-name"]').text()).toBe('Sprint 12 - Release')
    expect(headers(wrapper)).toEqual(HEADERS)
    expect(wrapper.findAll('[data-testid^="meeting-row-"]').map((row) => row.attributes('data-testid'))).toEqual([
      'meeting-row-101',
      'meeting-row-102',
      'meeting-row-103',
      'meeting-row-104',
    ])
    expect(cell(wrapper, 101, 'Projet').text()).toBe('Website')
    expect(cell(wrapper, 101, 'Titre').text()).toBe('Planned and finished')
    expect(cell(wrapper, 101, 'Type').text()).toBe('Feature')
    expect(cell(wrapper, 101, 'Assignés').text()).toContain('Alice')
    expect(cell(wrapper, 101, 'Assignés').text()).toContain('Bob')
  })

  it('never shows the DoD', () => {
    const withDod = meetingReport(12, [meetingRow(101, { dod: { type: 'doc', content: [] }, title: 'Task with a DoD' })]) as unknown as MeetingReport
    const wrapper = render(withDod)

    expect(headers(wrapper).some((header) => /dod|definition of done/i.test(header))).toBe(false)
    expect(wrapper.text()).not.toMatch(/\bDoD\b|Definition of done/i)
  })

  it('labels the statuses, Not planned for a task added during the sprint', () => {
    const wrapper = render()

    expect(cell(wrapper, 101, 'Statut au début du sprint').text()).toBe('To do')
    expect(cell(wrapper, 101, 'Statut à la fin du sprint').text()).toBe('Done')
    expect(cell(wrapper, 101, 'Statut attendu').text()).toBe('Done')
    expect(cell(wrapper, 102, 'Statut au début du sprint').text()).toBe('In progress')
    expect(cell(wrapper, 102, 'Statut attendu').text()).toBe('In progress')

    expect(cell(wrapper, 103, 'Statut au début du sprint').text()).toBe('Not planned')
    expect(cell(wrapper, 103, 'Statut attendu').text()).toBe('Not planned')
    expect(cell(wrapper, 103, 'Statut à la fin du sprint').text()).toBe('To do')
    expect(wrapper.text()).not.toContain('not_planned')
    expect(wrapper.text()).not.toContain('in_progress')
  })

  it('never shows Blocked as the expected status, even for a blocked task', () => {
    const wrapper = render()

    for (const id of [101, 102, 103, 104]) {
      expect(['In progress', 'Done', 'Not planned']).toContain(cell(wrapper, id, 'Statut attendu').text())
    }
    expect(cell(wrapper, 102, 'Statut attendu').text()).not.toMatch(/blocked/i)
  })

  it('shows the blockage, story points change and deletion comments', () => {
    const wrapper = render()

    const comments = cell(wrapper, 102, 'Commentaires')
    expect(comments.findAll('[data-kind]').map((comment) => comment.attributes('data-kind'))).toEqual(['blockage', 'closing'])
    expect(comments.get('[data-kind="blockage"]').text()).toContain('Waiting for the API')
    expect(comments.get('[data-kind="blockage"]').text()).toContain('Alice')
    expect(comments.get('[data-kind="closing"]').text()).toContain('Scope grew: 7 points now')

    const archive = cell(wrapper, 104, 'Commentaires')
    expect(archive.get('[data-kind="archive"]').text()).toContain('No longer needed')

    expect(cell(wrapper, 101, 'Commentaires').findAll('[data-kind]')).toHaveLength(0)
  })

  it('distinguishes the initial and the revised story points', () => {
    const wrapper = render()

    expect(cell(wrapper, 102, 'Story points prévus').text()).toBe('2')
    expect(cell(wrapper, 102, 'Total initial').text()).toBe('5')
    expect(cell(wrapper, 102, 'Story points réalisés').text()).toBe('1')
    expect(cell(wrapper, 102, 'Story points restants').text()).toBe('6')
    expect(cell(wrapper, 102, 'Total révisé').text()).toBe('7')

    expect(cell(wrapper, 103, 'Story points prévus').text()).toBe('-')
    expect(cell(wrapper, 103, 'Total initial').text()).toBe('2')
    expect(cell(wrapper, 104, 'Total révisé').text()).toBe('-')
  })
})
