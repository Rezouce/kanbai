import { describe, expect, it } from 'vitest'
import { commentRequired, storyPointsModified } from './fakeSprintClosingRule'

/**
 * TASK 053 (moved by TASK 175): SprintClosingRule::storyPointsModified() / commentRequired() in
 * fakeSprintClosingRule.ts, the test-only copy used by the fake backend.
 *
 * - storyPointsModified(initialTotal, done, remaining): the revised total (revisedTotal()) differs
 *   from the initial total (null counts 0); false when done is null.
 * - commentRequired(initialTotal, done, remaining, comment): modified and the comment is null or blank.
 * - ClosingViolation gains 'comment_required'.
 */
describe('storyPointsModified', () => {
  it.each([
    [5, 2, 3, false],
    [3, 3, null, false],
    [5, 4, 3, true],
    [5, 1, 1, true],
    [1.5, 1, 1, true],
    [null, 0, null, false],
    [null, 1, 2, true],
    [5, null, 3, false],
  ] as const)('initial %s, done %s, remaining %s -> %s', (initial, done, remaining, expected) => {
    expect(storyPointsModified(initial, done, remaining)).toBe(expected)
  })
})

describe('commentRequired', () => {
  it('requires a non-blank comment when the story points change', () => {
    expect(commentRequired(5, 1, 1, null)).toBe(true)
    expect(commentRequired(5, 1, 1, '')).toBe(true)
    expect(commentRequired(5, 1, 1, '  \n ')).toBe(true)
    expect(commentRequired(5, 1, 1, 'Smaller')).toBe(false)
    expect(commentRequired(5, 2, 3, null)).toBe(false)
    expect(commentRequired(5, null, null, null)).toBe(false)
  })
})
