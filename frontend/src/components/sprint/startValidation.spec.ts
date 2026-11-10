import { describe, expect, it } from 'vitest'
import { startViolationMessage, type StartViolation } from './startValidation'

/**
 * TASK 049, adapted by TASK 138: startValidation.ts only formats the start violations computed
 * by the server (App\Domain\Sprint\SprintStartRule, the single rule; its former frontend mirror
 * isMissingStoryPoints/startViolation/warnsMissingStoryPoints is gone). The rule cases of this
 * file (missing story points, violation order, allowed missing story points warning) are checked
 * in tests/Unit/Sprint/SprintStartRuleTest.php and, through the API, in
 * tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php
 * (testTheStartViolationsAreComputedByTheServer).
 *
 * - type StartViolation = 'not_ready_for_work' | 'missing_required_story_points' (the "violation"
 *   values of POST /api/teams/{id}/sprint-start-validation).
 * - startViolationMessage(violation: StartViolation): string, the French message of TASK 112.
 */
describe('startViolationMessage', () => {
  it('formats a task not Ready for work', () => {
    expect(startViolationMessage('not_ready_for_work')).toBe('Pas Ready for work : ne peut pas entrer dans le sprint.')
  })

  it('formats missing required story points', () => {
    expect(startViolationMessage('missing_required_story_points')).toBe(
      'Story points obligatoires : ne peut pas entrer dans le sprint.',
    )
  })

  it('has a distinct message for every violation of the server', () => {
    const violations: StartViolation[] = ['not_ready_for_work', 'missing_required_story_points']
    expect(new Set(violations.map(startViolationMessage)).size).toBe(violations.length)
  })
})
