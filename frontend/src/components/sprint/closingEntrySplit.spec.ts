import { describe, expect, it } from 'vitest'
import { closingViolationLabel, commentRequired, storyPointsModified, type ClosingViolation } from './closingEntry'

/**
 * TASK 145: the client mirror of SprintClosingRule (closingEntry.ts) applies the TASK 123 rule,
 * the cases of tests/Unit/Sprint/SprintClosingStoryPointsSplitTest.php.
 *
 * - storyPointsModified(initialTotal, done, remaining, planned?) and
 *   commentRequired(initialTotal, done, remaining, comment, planned?): same argument order as
 *   SprintClosingRule. Planned known: done different from planned, or remaining (empty = 0)
 *   different from max(0, initial total - planned), is a modification even at an unchanged total.
 *   Planned unknown (null or omitted): only the total is compared.
 * - closingViolationLabel(violation): the French label of a violation code of the server
 *   (never the code itself; an unknown code gets a generic French label).
 */
describe('storyPointsModified with the planned story points (TASK 123 mirror)', () => {
  it.each([
    ['nothing changed, partially planned', 5, 3, 3, 2, false],
    ['nothing changed, fully planned and done', 3, 3, 3, 0, false],
    ['nothing changed, fully planned, empty remaining', 3, 3, 3, null, false],
    ['done changed, same total', 5, 3, 4, 1, true],
    ['done lowered, same total', 5, 5, 1, 4, true],
    ['done zero, same total', 2, 2, 0, 2, true],
    ['remaining changed alone', 5, 3, 3, 4, true],
    ['remaining lowered alone', 5, 3, 3, 1, true],
    ['total changed', 5, 3, 4, 3, true],
    ['fractional move, same total', 3, 1.5, 2, 1, true],
    ['planned without initial total, unchanged', null, 0, 0, 0, false],
    ['planned unknown, same total, split moved', 5, null, 1, 4, false],
    ['planned unknown, total changed', 5, null, 1, 1, true],
    ['done empty', 5, 3, null, 2, false],
    ['TASK 145: 5 planned / total 5, 3 done + 2 remaining', 5, 5, 3, 2, true],
    ['TASK 145: Done, 3 planned / total 5, 5 done + 0 remaining', 5, 3, 5, 0, true],
  ] as const)('%s', (_name, initial, planned, done, remaining, expected) => {
    expect(storyPointsModified(initial, done, remaining, planned)).toBe(expected)
  })
})

describe('commentRequired with the planned story points (TASK 123 mirror)', () => {
  it.each([
    ['done changed alone, same total, no comment: refused', 5, 3, 4, 1, null, true],
    ['done changed alone, same total, blank comment: refused', 5, 3, 4, 1, ' \t\n', true],
    ['remaining changed alone, no comment: refused', 5, 3, 3, 4, null, true],
    ['nothing changed, no comment: accepted', 5, 3, 3, 2, null, false],
    ['nothing changed, Done task, no comment: accepted', 2, 2, 2, 0, null, false],
    ['done changed, commented: accepted', 5, 3, 4, 1, 'Moved forward', false],
    ['remaining changed, commented: accepted', 5, 3, 3, 4, 'Bigger than expected', false],
  ] as const)('%s', (_name, initial, planned, done, remaining, comment, expected) => {
    expect(commentRequired(initial, done, remaining, comment, planned)).toBe(expected)
  })
})

describe('closingViolationLabel', () => {
  const codes: ClosingViolation[] = [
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
