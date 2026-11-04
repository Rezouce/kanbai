export type PlannedViolation = 'negative' | 'missing' | 'exceeds_estimate'

/**
 * Why a planned story points value is refused, null when valid: negative, then missing (empty
 * while required), then above the estimate (a missing estimate counts as 0). Mirror of
 * App\Domain\Sprint\PlannedStoryPoints (the server is the reference).
 */
export function checkPlanned(
  planned: number | null,
  estimated: number | null,
  storyPointsRequired: boolean,
): PlannedViolation | null {
  if (planned !== null && planned < 0) {
    return 'negative'
  }
  if (planned === null) {
    return storyPointsRequired ? 'missing' : null
  }
  return planned > (estimated ?? 0) ? 'exceeds_estimate' : null
}

/** Sum of the non-empty planned values. */
export function plannedTotal(values: (number | null)[]): number {
  return values.reduce<number>((total, value) => total + (value ?? 0), 0)
}

/**
 * One entry per item: the previous value when it has one (empty included), else its estimate.
 * Entries of other tasks are dropped.
 */
export function initialPlanned(
  items: { id: number; estimatedStoryPoints: number | null }[],
  previous: Record<number, number | null>,
): Record<number, number | null> {
  const planned: Record<number, number | null> = {}
  for (const item of items) {
    planned[item.id] = item.id in previous ? previous[item.id] : item.estimatedStoryPoints
  }
  return planned
}
