/** Why a selected task cannot enter a sprint at its start (the "violation" of the server). */
export type StartViolation = 'not_ready_for_work' | 'missing_required_story_points'

const MESSAGES: Record<StartViolation, string> = {
  not_ready_for_work: 'Pas Ready for work : ne peut pas entrer dans le sprint.',
  missing_required_story_points: 'Story points obligatoires : ne peut pas entrer dans le sprint.',
}

/** French message of a violation computed by the server (App\Domain\Sprint\SprintStartRule). */
export function startViolationMessage(violation: StartViolation): string {
  return MESSAGES[violation]
}

/** Why the planned story points of a task are refused by the server (PlannedStoryPoints). */
export type PlannedViolation = 'negative' | 'missing' | 'exceeds_estimate'

const PLANNED_MESSAGES: Record<PlannedViolation, string> = {
  negative: 'Ne doit pas être négatif.',
  missing: 'Story points obligatoires.',
  exceeds_estimate: "Ne doit pas dépasser l'estimation.",
}

/** French message of a planned story points violation computed by the server. */
export function plannedViolationMessage(violation: PlannedViolation): string {
  return PLANNED_MESSAGES[violation]
}
