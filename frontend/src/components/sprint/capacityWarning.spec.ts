import { describe, expect, it } from 'vitest'
import { capacityWarningMessage } from './capacityWarning'

/**
 * TASK 048, adapted by TASK 138: capacityWarning.ts only formats the capacity check computed by
 * the server (App\Domain\Sprint\CapacityDeviation, the single rule; its former frontend mirror
 * capacityDeviation/isCapacityWarning is gone). The rule cases of this file (formula, null or
 * zero average, strictly above 10 %) are checked in tests/Unit/Sprint/CapacityDeviationTest.php
 * and, through the API, in tests/Functional/SprintRuleResults/SprintRuleResultsApiTest.php.
 *
 * - capacityWarningMessage(plannedStoryPoints: number, capacity: { thresholdPercent: number,
 *   averageDoneStoryPoints: number | null }): string, the paragraph of the preparation warning:
 *   "Le total prévu (<planned>) s'écarte de plus de <thresholdPercent> % de la capacité moyenne
 *   des derniers sprints (<average>)." (the numbers as given, no rounding).
 */
describe('capacityWarningMessage', () => {
  it('formats the warning with the values of the server', () => {
    expect(capacityWarningMessage(12, { thresholdPercent: 10, averageDoneStoryPoints: 10 })).toBe(
      "Le total prévu (12) s'écarte de plus de 10 % de la capacité moyenne des derniers sprints (10).",
    )
    expect(capacityWarningMessage(8.5, { thresholdPercent: 10, averageDoneStoryPoints: 10.25 })).toBe(
      "Le total prévu (8.5) s'écarte de plus de 10 % de la capacité moyenne des derniers sprints (10.25).",
    )
  })

  it('takes the threshold from the server, never its own', () => {
    expect(capacityWarningMessage(12, { thresholdPercent: 25, averageDoneStoryPoints: 10 })).toContain(
      "s'écarte de plus de 25 %",
    )
    expect(capacityWarningMessage(12, { thresholdPercent: 25, averageDoneStoryPoints: 10 })).not.toContain('10 %')
  })
})
