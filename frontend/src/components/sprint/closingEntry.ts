/**
 * Display of the violations of the sprint closing. The rule itself (App\Domain\Sprint\SprintClosingRule)
 * is applied by the server only (TASK 175): the codes come from POST .../closing-validation.
 */
export type ClosingViolation =
  | 'done_story_points_required'
  | 'invalid_done_story_points'
  | 'remaining_story_points_required'
  | 'remaining_story_points_not_positive'
  | 'remaining_story_points_not_zero'
  | 'comment_required'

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
