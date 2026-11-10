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
