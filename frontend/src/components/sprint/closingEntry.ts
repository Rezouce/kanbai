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
 * Whether the story points are modified. Mirror of SprintClosingRule::storyPointsModified(): the
 * revised total differs from the initial total (null counts 0); false when the done value is
 * empty. Total unchanged: when the planned story points are known, a move between done and
 * remaining is a modification too (done different from planned, or remaining different from
 * max(0, initial total - planned)) (TASK 123, 145).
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

/** A modification of the story points needs a non-blank comment. Mirror of SprintClosingRule::commentRequired(). */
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

const VIOLATION_LABELS: Record<ClosingViolation, string> = {
  done_story_points_required: 'Story points réalisés obligatoires.',
  invalid_done_story_points: 'Les story points réalisés doivent être supérieurs ou égaux à 0.',
  remaining_story_points_required: 'Story points restants obligatoires.',
  remaining_story_points_not_positive: 'Les story points restants doivent être supérieurs à 0.',
  remaining_story_points_not_zero: "Une tâche Done n'a pas de story points restants.",
  comment_required: 'Un commentaire est obligatoire quand les story points changent.',
}

/** French label of a violation code; a generic one for an unknown code (never the code itself). */
export function closingViolationLabel(violation: string): string {
  return Object.hasOwn(VIOLATION_LABELS, violation)
    ? VIOLATION_LABELS[violation as ClosingViolation]
    : 'Valeur refusée par le serveur.'
}
