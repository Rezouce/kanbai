import { describe, expect, it } from 'vitest'
import { checkPlanned, initialPlanned, plannedTotal } from './plannedStoryPoints'

/**
 * TASK 046: frontend/src/components/sprint/plannedStoryPoints.ts, client mirror of
 * App\Domain\Sprint\PlannedStoryPoints (the server is the reference).
 *
 * - checkPlanned(planned: number | null, estimated: number | null, storyPointsRequired: boolean):
 *   PlannedViolation | null, PlannedViolation = 'negative' | 'missing' | 'exceeds_estimate',
 *   checked in this order: negative (< 0), missing (null while required), exceeds_estimate
 *   (> estimate, a missing estimate counting as 0).
 * - plannedTotal(values: (number | null)[]): number, the sum of the non-null values.
 * - initialPlanned(items: { id, estimatedStoryPoints }[], previous: Record<number, number | null>):
 *   Record<number, number | null>, one entry per item: the previous value when the item has one
 *   (null included), else the estimate. Entries of other tasks are dropped.
 */
describe('checkPlanned', () => {
  it('accepts a value up to the estimate', () => {
    expect(checkPlanned(5, 5, true)).toBeNull()
    expect(checkPlanned(2.5, 5, true)).toBeNull()
    expect(checkPlanned(0, 5, true)).toBeNull()
  })

  it('refuses a value above the estimate', () => {
    expect(checkPlanned(5.5, 5, true)).toBe('exceeds_estimate')
    expect(checkPlanned(1, null, false)).toBe('exceeds_estimate')
  })

  it('refuses a negative value first', () => {
    expect(checkPlanned(-1, 5, true)).toBe('negative')
    expect(checkPlanned(-1, null, false)).toBe('negative')
  })

  it('accepts an empty value only when story points are not required', () => {
    expect(checkPlanned(null, 5, false)).toBeNull()
    expect(checkPlanned(null, null, false)).toBeNull()
    expect(checkPlanned(null, 5, true)).toBe('missing')
  })
})

describe('plannedTotal', () => {
  it('sums the non-empty values', () => {
    expect(plannedTotal([])).toBe(0)
    expect(plannedTotal([null])).toBe(0)
    expect(plannedTotal([3, null, 2.5])).toBeCloseTo(5.5)
  })
})

describe('initialPlanned', () => {
  const items = [
    { id: 1, estimatedStoryPoints: 3 },
    { id: 2, estimatedStoryPoints: null },
    { id: 3, estimatedStoryPoints: 5 },
  ]

  it('prefills with the estimate', () => {
    expect(initialPlanned(items, {})).toEqual({ 1: 3, 2: null, 3: 5 })
  })

  it('keeps the values already entered, empty ones included, and drops the others', () => {
    expect(initialPlanned(items, { 1: 2, 3: null, 9: 4 })).toEqual({ 1: 2, 2: null, 3: null })
  })
})
