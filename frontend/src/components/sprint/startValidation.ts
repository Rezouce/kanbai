/** Why a selected task cannot enter a sprint at its start. */
export type StartViolation = 'not_ready_for_work' | 'missing_required_story_points'

/**
 * The task has no estimate or no planned story points. Mirror of
 * App\Domain\Sprint\SprintStartRule (the server is the reference).
 */
export function isMissingStoryPoints(estimated: number | null, planned: number | null): boolean {
  return estimated === null || planned === null
}

/** null when the task may enter the sprint; checked in order: not ready, missing required story points. */
export function startViolation(
  readyForWork: boolean,
  estimated: number | null,
  planned: number | null,
  storyPointsRequired: boolean,
): StartViolation | null {
  if (!readyForWork) {
    return 'not_ready_for_work'
  }
  if (storyPointsRequired && isMissingStoryPoints(estimated, planned)) {
    return 'missing_required_story_points'
  }
  return null
}

/** Without story points while the rules allow it: the user is warned and must confirm. */
export function warnsMissingStoryPoints(
  estimated: number | null,
  planned: number | null,
  storyPointsRequired: boolean,
): boolean {
  return !storyPointsRequired && isMissingStoryPoints(estimated, planned)
}
