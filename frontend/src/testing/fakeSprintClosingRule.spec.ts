import { describe, expect, it } from 'vitest'
import { closingViolations, revisedTotal } from './fakeSprintClosingRule'

/**
 * TASK 052 (moved by TASK 175): fakeSprintClosingRule.ts, test-only copy of
 * App\Domain\Sprint\SprintClosingRule (the server is the reference).
 *
 * - closingViolations(done: boolean, doneStoryPoints: number | null, remainingStoryPoints: number | null): ClosingViolation[]
 *   [] when valid; order: the done violation, then the remaining one.
 *   done value: required ('done_story_points_required'), finite and >= 0 ('invalid_done_story_points').
 *   Task not Done: remaining required ('remaining_story_points_required'), finite and > 0
 *   ('remaining_story_points_not_positive'). Task Done: remaining empty or 0, else
 *   'remaining_story_points_not_zero'. No upper bound (the initial total may be exceeded).
 * - revisedTotal(doneStoryPoints, remainingStoryPoints): done + remaining (empty remaining = 0),
 *   null when done is empty.
 */
describe('closingViolations', () => {
  it('accepts valid entries, 0 done and values above the initial total', () => {
    expect(closingViolations(false, 2, 3)).toEqual([])
    expect(closingViolations(false, 0, 1)).toEqual([])
    expect(closingViolations(false, 100, 100)).toEqual([])
    expect(closingViolations(true, 5, 0)).toEqual([])
    expect(closingViolations(true, 0, null)).toEqual([])
  })

  it('requires the done value for every task', () => {
    expect(closingViolations(false, null, 1)).toEqual(['done_story_points_required'])
    expect(closingViolations(true, null, 0)).toEqual(['done_story_points_required'])
    expect(closingViolations(false, -1, 1)).toEqual(['invalid_done_story_points'])
    expect(closingViolations(false, Number.NaN, 1)).toEqual(['invalid_done_story_points'])
  })

  it('requires a strictly positive remaining value when the task is not Done', () => {
    expect(closingViolations(false, 1, null)).toEqual(['remaining_story_points_required'])
    expect(closingViolations(false, 1, 0)).toEqual(['remaining_story_points_not_positive'])
    expect(closingViolations(false, 1, -2)).toEqual(['remaining_story_points_not_positive'])
    expect(closingViolations(false, null, null)).toEqual([
      'done_story_points_required',
      'remaining_story_points_required',
    ])
  })

  it('requires a remaining value of 0 when the task is Done', () => {
    expect(closingViolations(true, 1, 0.5)).toEqual(['remaining_story_points_not_zero'])
    expect(closingViolations(true, -1, 2)).toEqual(['invalid_done_story_points', 'remaining_story_points_not_zero'])
  })
})

describe('revisedTotal', () => {
  it('sums done and remaining', () => {
    expect(revisedTotal(2, 3.5)).toBe(5.5)
    expect(revisedTotal(4, null)).toBe(4)
    expect(revisedTotal(0, 0)).toBe(0)
    expect(revisedTotal(null, 3)).toBeNull()
  })
})
