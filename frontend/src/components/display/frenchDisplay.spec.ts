import { describe, expect, it } from 'vitest'
import { closingViolationLabel, formatDateTime, statusLabel } from './frenchDisplay'
import { closingViolationLabel as closingEntryViolationLabel } from '../sprint/closingEntry'

/**
 * TASK 171: single display utility of the sprint and history screens (frenchDisplay.ts).
 *
 * - statusLabel(code): product vocabulary of Kanbai.md for a task status, a status at start/end or an
 *   expected status (todo -> To do, in_progress -> In progress, done -> Done, not_planned -> Not
 *   planned, blocked -> Blocked); "-" for null/undefined; "Statut inconnu" for an unknown code
 *   (never the code itself).
 * - closingViolationLabel(code): French label of a closing violation (the one of closingEntry.ts,
 *   which re-exports it); generic label for an unknown code.
 * - formatDateTime(iso): an RFC 3339 UTC date shown in local time,
 *   Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' }) ("13/10/2026 10:00");
 *   "-" for null/undefined or an unreadable value (never the raw string).
 */

const ISO = /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/

describe('statusLabel (TASK 171)', () => {
  it.each([
    ['todo', 'To do'],
    ['in_progress', 'In progress'],
    ['done', 'Done'],
    ['not_planned', 'Not planned'],
    ['blocked', 'Blocked'],
  ])('labels %s as %s', (code, label) => {
    expect(statusLabel(code)).toBe(label)
  })

  it('shows "-" without a status', () => {
    expect(statusLabel(null)).toBe('-')
    expect(statusLabel(undefined)).toBe('-')
  })

  it('never shows an unknown code', () => {
    expect(statusLabel('waiting_review')).toBe('Statut inconnu')
  })
})

describe('closingViolationLabel (TASK 171)', () => {
  it('labels the closing violations in French', () => {
    expect(closingViolationLabel('comment_required')).toBe('Un commentaire est obligatoire quand les story points changent.')
    expect(closingViolationLabel('remaining_story_points_required')).toBe('Story points restants obligatoires.')
    expect(closingViolationLabel('something_else')).toBe('Valeur refusée par le serveur.')
  })

  it('is the label used by the closing entry (single source)', () => {
    expect(closingEntryViolationLabel).toBe(closingViolationLabel)
  })
})

describe('formatDateTime (TASK 171)', () => {
  const local = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' })

  it('shows a UTC date in local time, French format', () => {
    const iso = '2026-10-13T12:00:00.000+00:00'

    expect(formatDateTime(iso)).toBe(local.format(new Date(iso)))
    expect(formatDateTime(iso)).toMatch(/^13\/10\/2026 \d{2}:\d{2}$/)
    expect(formatDateTime(iso)).not.toMatch(ISO)
  })

  it('shows "-" without a readable date', () => {
    expect(formatDateTime(null)).toBe('-')
    expect(formatDateTime(undefined)).toBe('-')
    expect(formatDateTime('not a date')).toBe('-')
  })
})
