import { describe, expect, it } from 'vitest'
import { isMissingStoryPoints, startViolation, warnsMissingStoryPoints } from './startValidation'

/**
 * TASK 049: frontend/src/components/sprint/startValidation.ts, mirror of
 * App\Domain\Sprint\SprintStartRule (the server is the reference).
 *
 * - isMissingStoryPoints(estimated, planned): the estimate or the planned value is null.
 * - startViolation(readyForWork, estimated, planned, storyPointsRequired):
 *   'not_ready_for_work' | 'missing_required_story_points' | null, checked in this order.
 * - warnsMissingStoryPoints(estimated, planned, storyPointsRequired): missing and not required.
 */
describe('startValidation', () => {
  it('detects missing story points', () => {
    expect(isMissingStoryPoints(5, 3)).toBe(false)
    expect(isMissingStoryPoints(0, 0)).toBe(false)
    expect(isMissingStoryPoints(5, null)).toBe(true)
    expect(isMissingStoryPoints(null, 0)).toBe(true)
  })

  it('refuses a task not ready for work first', () => {
    expect(startViolation(false, 5, 3, false)).toBe('not_ready_for_work')
    expect(startViolation(false, null, null, true)).toBe('not_ready_for_work')
  })

  it('refuses missing story points when required', () => {
    expect(startViolation(true, 5, null, true)).toBe('missing_required_story_points')
    expect(startViolation(true, null, 0, true)).toBe('missing_required_story_points')
    expect(startViolation(true, 5, 3, true)).toBeNull()
  })

  it('allows missing story points when not required, with a warning', () => {
    expect(startViolation(true, null, null, false)).toBeNull()
    expect(warnsMissingStoryPoints(null, null, false)).toBe(true)
    expect(warnsMissingStoryPoints(5, null, true)).toBe(false)
    expect(warnsMissingStoryPoints(5, 3, false)).toBe(false)
  })
})
