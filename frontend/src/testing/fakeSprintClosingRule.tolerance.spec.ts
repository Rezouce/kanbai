import { describe, expect, it } from 'vitest'
import { commentRequired, storyPointsModified } from './fakeSprintClosingRule'

/**
 * TASK 178: the test-only copy of SprintClosingRule (fakeSprintClosingRule.ts) compares story
 * points with the same tolerance as StoryPoints::equals() (abs(a - b) < 1e-9), the cases of
 * tests/Unit/Sprint/SprintClosingStoryPointsToleranceTest.php.
 */
describe('storyPointsModified with decimal story points (TASK 178 mirror)', () => {
  it.each([
    ['0.1 done + 0.2 remaining for 0.3', 0.3, 0.1, 0.2, null, false],
    ['0.2 done + 0.1 remaining for 0.3', 0.3, 0.2, 0.1, null, false],
    ['0.1 done + 0.2 remaining for 0.3, 0.1 planned', 0.3, 0.1, 0.2, 0.1, false],
    ['0.6 done + 0.1 remaining for 0.7, 0.6 planned', 0.7, 0.6, 0.1, 0.6, false],
    ['real fractional change still detected', 0.3, 0.1, 0.25, null, true],
    ['move between done and remaining still detected', 0.3, 0.2, 0.1, 0.1, true],
    ['no initial total, values entered', null, 1, 2, null, true],
    ['no initial total, done only', null, 0.5, null, null, true],
    ['no initial total, zero revised total', null, 0, null, null, false],
  ] as const)('%s', (_label, initial, done, remaining, planned, expected) => {
    expect(storyPointsModified(initial, done, remaining, planned)).toBe(expected)
  })

  it('requires no comment for a floating-point artefact', () => {
    expect(commentRequired(0.3, 0.1, 0.2, null)).toBe(false)
    expect(commentRequired(0.3, 0.1, 0.2, null, 0.1)).toBe(false)
  })

  it('requires a comment for a task without initial story points', () => {
    expect(commentRequired(null, 1, 2, null)).toBe(true)
    expect(commentRequired(null, 1, 2, '  ')).toBe(true)
    expect(commentRequired(null, 1, 2, 'Not estimated before the sprint')).toBe(false)
  })
})
