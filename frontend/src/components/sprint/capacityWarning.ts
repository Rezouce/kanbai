/** Capacity warning threshold: a relative deviation strictly above 10 %. */
export const CAPACITY_WARNING_THRESHOLD = 0.1

/**
 * abs(planned - average) / average, null without average (no closed sprint) or with a zero
 * average. Mirror of App\Domain\Sprint\CapacityDeviation (the server is the reference).
 */
export function capacityDeviation(planned: number, average: number | null): number | null {
  if (average === null || average === 0) {
    return null
  }
  return Math.abs(planned - average) / average
}

/** The deviation is strictly above the threshold (never without a usable average). */
export function isCapacityWarning(planned: number, average: number | null): boolean {
  const deviation = capacityDeviation(planned, average)
  return deviation !== null && deviation > CAPACITY_WARNING_THRESHOLD
}
