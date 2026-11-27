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

/** StoryPoints::equals() for two numbers: tolerance of 1e-9 (0.1 + 0.2 equals 0.3). */
function sameStoryPoints(a: number, b: number): boolean {
  return Math.abs(a - b) < 1e-9
}

/**
 * SprintClosingRule::storyPointsModified(): the revised total differs from the initial total (null
 * counts 0, so a non-zero revised total is a modification); false when done is empty. Total
 * unchanged: when the planned story points are known, done different from planned, or remaining
 * different from max(0, initial total - planned), is a modification too (TASK 123, 145). Values are
 * compared with the tolerance of StoryPoints::equals(), 1e-9 (TASK 178).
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
  if (!sameStoryPoints(revised, initial)) {
    return true
  }
  if (plannedStoryPoints === null) {
    return false
  }

  return (
    !sameStoryPoints(doneStoryPoints as number, plannedStoryPoints) ||
    !sameStoryPoints(remainingStoryPoints ?? 0, Math.max(0, initial - plannedStoryPoints))
  )
}

/** SprintClosingRule::commentRequired(): a modification needs a non-blank comment, except for a task without planned story points. */
export function commentRequired(
  initialTotal: number | null,
  doneStoryPoints: number | null,
  remainingStoryPoints: number | null,
  comment: string | null,
  plannedStoryPoints: number | null = null,
  withoutPlannedStoryPoints = false,
): boolean {
  return (
    !withoutPlannedStoryPoints &&
    storyPointsModified(initialTotal, doneStoryPoints, remainingStoryPoints, plannedStoryPoints) &&
    (comment === null || !/[^\s\p{Z}​-‍⁠﻿]/u.test(comment))
  )
}
