import { describe, expect, it } from 'vitest'
import { closingViolationLabel } from './closingEntry'

/**
 * closingEntry.ts keeps only the display of the closing violations (TASK 175: the rule itself,
 * App\Domain\Sprint\SprintClosingRule, is applied by the server only).
 *
 * - closingViolationLabel(violation): the French label of a violation code of the server (never
 *   the code itself; an unknown code gets a generic French label).
 */
describe('closingViolationLabel', () => {
  const codes = [
    'done_story_points_required',
    'invalid_done_story_points',
    'remaining_story_points_required',
    'remaining_story_points_not_positive',
    'remaining_story_points_not_zero',
    'comment_required',
  ]

  it.each(codes)('gives a French label to %s, never the code', (code) => {
    const label = closingViolationLabel(code)
    expect(label).not.toContain(code)
    expect(label).not.toMatch(/[a-z]+_[a-z_]+/)
    expect(label.trim()).not.toBe('')
  })

  it('says a comment is required for comment_required', () => {
    expect(closingViolationLabel('comment_required')).toMatch(/commentaire/i)
  })

  it('does not show an unknown code either', () => {
    const label = closingViolationLabel('some_new_violation')
    expect(label).not.toContain('some_new_violation')
    expect(label.trim()).not.toBe('')
  })
})
