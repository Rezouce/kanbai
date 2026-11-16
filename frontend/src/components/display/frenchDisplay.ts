/**
 * TASK 171: single display utility of the sprint and history screens. Plain functions that turn the
 * codes of the API into the product vocabulary (statuses), French labels (closing violations) and
 * local-time dates; a raw code or an ISO date is never shown.
 */

/**
 * Violations of the sprint closing. The rule itself (App\Domain\Sprint\SprintClosingRule) is applied
 * by the server only (TASK 175): the codes come from POST .../closing-validation.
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

const STATUS_LABELS: Record<string, string> = {
  todo: 'To do',
  in_progress: 'In progress',
  done: 'Done',
  not_planned: 'Not planned',
  blocked: 'Blocked',
}

/** Product label of a task status, a status at start/end or an expected status; "-" without status. */
export function statusLabel(code: string | null | undefined): string {
  if (code === null || code === undefined) {
    return '-'
  }
  return Object.hasOwn(STATUS_LABELS, code) ? STATUS_LABELS[code] : 'Statut inconnu'
}

const DATE_TIME = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' })

/** An RFC 3339 date in local time ("13/10/2026 10:00"); "-" when missing or unreadable. */
export function formatDateTime(iso: string | null | undefined): string {
  if (iso === null || iso === undefined) {
    return '-'
  }
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? '-' : DATE_TIME.format(date)
}
