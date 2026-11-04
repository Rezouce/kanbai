import { describe, expect, it } from 'vitest'
import { capacityDeviation, isCapacityWarning } from './capacityWarning'

/**
 * TASK 048: client mirror of App\Domain\Sprint\CapacityDeviation (the server is the reference).
 *
 * - capacityDeviation(planned, average): abs(planned - average) / average, null when the average
 *   is null (no closed sprint) or 0.
 * - isCapacityWarning(planned, average): deviation strictly above 10 % (never when null).
 */
describe('capacityDeviation', () => {
  it('follows the formula', () => {
    expect(capacityDeviation(15, 10)).toBeCloseTo(0.5)
    expect(capacityDeviation(5, 10)).toBeCloseTo(0.5)
    expect(capacityDeviation(10, 10)).toBe(0)
  })

  it('is null without average or with a zero average', () => {
    expect(capacityDeviation(12, null)).toBeNull()
    expect(capacityDeviation(12, 0)).toBeNull()
  })
})

describe('isCapacityWarning', () => {
  it('warns only strictly above 10 %', () => {
    expect(isCapacityWarning(11, 10)).toBe(false)
    expect(isCapacityWarning(9, 10)).toBe(false)
    expect(isCapacityWarning(11.01, 10)).toBe(true)
    expect(isCapacityWarning(8.99, 10)).toBe(true)
  })

  it('never warns without a usable average', () => {
    expect(isCapacityWarning(50, null)).toBe(false)
    expect(isCapacityWarning(50, 0)).toBe(false)
  })
})
