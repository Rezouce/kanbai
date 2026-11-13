/**
 * Test-only copy of App\Domain\Sprint\SprintClosingRule, used by fakeSprintClosingBackend.ts to
 * answer POST .../closing-validation like the server (TASK 175: the frontend has no copy of this
 * rule any more, it shows the violations and the storyPointsModified flag of the server). Kept
 * aligned with the PHP rule by fakeSprintClosingRule*.spec.ts (cases of
 * tests/Unit/Sprint/SprintClosingStoryPointsSplitTest.php).
 */

/** Why the values entered for a task at the sprint closing are refused (SprintClosingViolation). */
export type FakeClosingViolation =
  | 'done_story_points_required'
  | 'invalid_done_story_points'
  | 'remaining_story_points_required'
  | 'remaining_story_points_not_positive'
  | 'remaining_story_points_not_zero'
  | 'comment_required'

/**
 * SprintClosingRule::check(): [] when valid; the done violation first, then the remaining one.
 * Neither value is bounded by the initial total. comment_required is appended by the caller.
 */
export function closingViolations(
  done: boolean,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
): FakeClosingViolation[] {
  const violations: FakeClosingViolation[] = []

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

/** SprintClosingRule::revisedTotal(): done + remaining (empty remaining = 0); null when done is empty. */
export function revisedTotal(doneStoryPoints: number | null, remainingStoryPoints: number | null): number | null {
  return doneStoryPoints === null ? null : doneStoryPoints + (remainingStoryPoints ?? 0)
}

/**
 * SprintClosingRule::storyPointsModified(): the revised total differs from the initial total (null
 * counts 0); false when done is empty. Total unchanged: when the planned story points are known,
 * done different from planned, or remaining different from max(0, initial total - planned), is a
 * modification too (TASK 123, 145).
 */
export function storyPointsModified(
  initialTotal: number | null,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
  plannedStoryPoints: number | null = null,
): boolean {
  const revised = revisedTotal(doneStoryPoints, remainingStoryPoints)
  if (revised === null) {
    return false
  }
  const initial = initialTotal ?? 0
  if (revised !== initial) {
    return true
  }
  if (plannedStoryPoints === null) {
    return false
  }

  return (
    doneStoryPoints !== plannedStoryPoints ||
    (remainingStoryPoints ?? 0) !== Math.max(0, initial - plannedStoryPoints)
  )
}

/** SprintClosingRule::commentRequired(): a modification needs a non-blank comment. */
export function commentRequired(
  initialTotal: number | null,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
  comment: string | null,
  plannedStoryPoints: number | null = null,
): boolean {
  return (
    storyPointsModified(initialTotal, doneStoryPoints, remainingStoryPoints, plannedStoryPoints) &&
    (comment === null || !/[^\s\p{Z}]/u.test(comment))
  )
}
