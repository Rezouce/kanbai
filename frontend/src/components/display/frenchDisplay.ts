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

/** TASK 188: badge labels (the status names stay those of the specification). */
export const READY_FOR_WORK_LABEL = 'Prête pour le travail'
export const BLOCKED_LABEL = 'Bloquée'

/** French label of a refusal code of the API; `s` is the subject: « La tâche » or « La tâche « titre » ». */
const ERROR_LABELS: Record<string, (s: string) => string> = {
  already_in_sprint: (s) => `${s} est déjà dans le sprint actif.`,
  blocked: (s) => `${s} est bloquée : elle ne peut pas être ajoutée au sprint.`,
  not_ready_for_work: (s) => `${s} n'est pas prête pour le travail.`,
  missing_required_story_points: (s) => `${s} doit avoir des story points pour entrer dans un sprint.`,
  no_active_sprint: () => "L'équipe n'a pas de sprint actif.",
  team_has_active_sprint: () => "L'équipe a déjà un sprint actif : clôturez-le d'abord.",
  task_not_in_backlog: (s) => `${s} n'est pas dans le backlog de l'équipe.`,
  empty_sprint_selection: () => 'Sélectionnez au moins une tâche prête pour le travail.',
  sprint_start_refused: () =>
    'Le sprint ne peut pas démarrer : vérifiez les tâches sélectionnées, les story points prévus et les confirmations demandées.',
  sprint_selection_changed: () =>
    "Les tâches sélectionnées ne sont plus le haut du backlog de l'équipe (une tâche a été sautée ou le backlog a changé) : sélectionnez-les à nouveau.",
  sprint_closing_refused: () => 'Le sprint ne peut pas être clôturé : certaines saisies sont invalides.',
  task_not_in_sprint: (s) => `${s} n'est pas une tâche du sprint actif.`,
  task_locked_in_active_sprint: (s) => `${s} est dans un sprint actif : elle est verrouillée jusqu'à la clôture du sprint.`,
  backlog_move_impossible: () =>
    'Impossible de placer la tâche ici : elle se retrouverait entre deux tâches du sprint actif, dont le rang est figé.',
  invalid_backlog_reference: () =>
    'La tâche de référence ne peut pas servir de repère (autre équipe, tâche archivée ou la tâche elle-même).',
  task_archived: (s) => `${s} est archivée : elle est en lecture seule.`,
  concurrent_modification: (s) => `${s} a été modifiée en même temps par une autre requête : rechargez-la et réessayez.`,
  task_version_conflict: (s) => `${s} a été modifiée depuis son chargement : rechargez-la et réessayez.`,
  task_locked_after_closing: (s) => `${s} est Done dans un sprint clôturé : elle est figée et ne peut plus être modifiée.`,
  task_blocked: (s) => `${s} est bloquée : son statut ne peut pas changer avant son déblocage.`,
  invalid_status_transition: (s) => `${s} ne peut pas passer à ce statut.`,
  status_transition_outside_active_sprint: (s) => `${s} n'est pas dans un sprint actif : son statut ne peut pas changer.`,
  reopening_outside_active_sprint: (s) => `${s} est terminée et n'est pas dans un sprint actif : elle ne peut pas être rouverte.`,
  task_not_found: (s) => `${s} n'existe plus.`,
}

/**
 * TASK 188: French message of a refusal of the API, from its machine code (`code`, or `violation`).
 * Known code: its label (with the task title when given). Unknown code or no code: the message of
 * the error (server message as fallback). Not an Error: the fallback.
 */
export function apiErrorLabel(error: unknown, fallback: string, taskTitle?: string): string {
  if (!(error instanceof Error)) {
    return fallback
  }
  const code = (error as { code?: unknown }).code
  if (typeof code === 'string' && Object.hasOwn(ERROR_LABELS, code)) {
    return ERROR_LABELS[code](taskTitle === undefined ? 'La tâche' : `La tâche « ${taskTitle} »`)
  }

  return error.message
}
