/** Why the values entered for a task at the sprint closing are refused. */
export type ClosingViolation =
  | 'done_story_points_required'
  | 'invalid_done_story_points'
  | 'remaining_story_points_required'
  | 'remaining_story_points_not_positive'
  | 'remaining_story_points_not_zero'
  | 'comment_required'

/**
 * Violations of the values entered for a task at the sprint closing ([] when valid; the done
 * one first, then the remaining one). Mirror of App\Domain\Sprint\SprintClosingRule (the server
 * is the reference); neither value is bounded by the initial total. The comment requirement
 * (commentRequired()) is appended by the caller after these.
 */
export function closingViolations(
  done: boolean,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
): ClosingViolation[] {
  const violations: ClosingViolation[] = []

  if (doneStoryPoints === null) {
    violations.push('done_story_points_required')
  } else if (!Number.isFinite(doneStoryPoints) || doneStoryPoints < 0) {
    violations.push('invalid_done_story_points')
  }

  if (done) {
    if (remainingStoryPoints !== null && remainingStoryPoints !== 0) {
      violations.push('remaining_story_points_not_zero')
    }
  } else if (remainingStoryPoints === null) {
    violations.push('remaining_story_points_required')
  } else if (!Number.isFinite(remainingStoryPoints) || remainingStoryPoints <= 0) {
    violations.push('remaining_story_points_not_positive')
  }

  return violations
}

/** Done + remaining (an empty remaining counts 0); null when the done value is empty. */
export function revisedTotal(doneStoryPoints: number | null, remainingStoryPoints: number | null): number | null {
  return doneStoryPoints === null ? null : doneStoryPoints + (remainingStoryPoints ?? 0)
}

/**
 * Whether the revised total differs from the initial total (null counts 0); false when the done
 * value is empty. Mirror of SprintClosingRule::storyPointsModified().
 */
export function storyPointsModified(
  initialTotal: number | null,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
): boolean {
  const revised = revisedTotal(doneStoryPoints, remainingStoryPoints)
  return revised !== null && revised !== (initialTotal ?? 0)
}

/** A modification of the story points needs a non-blank comment. Mirror of SprintClosingRule::commentRequired(). */
export function commentRequired(
  initialTotal: number | null,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
  comment: string | null,
): boolean {
  return (
    storyPointsModified(initialTotal, doneStoryPoints, remainingStoryPoints) &&
    (comment === null || !/[^\s\p{Z}]/u.test(comment))
  )
}
