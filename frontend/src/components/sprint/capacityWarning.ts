/** The capacity check computed by the server, as far as the warning message needs it. */
export interface CapacityWarningDetails {
  /** The threshold of the server, in percent. */
  thresholdPercent: number
  averageDoneStoryPoints: number | null
}

/**
 * Message of the capacity warning, with the values given by the server (formatting only: the
 * rule, App\Domain\Sprint\CapacityDeviation, is applied by the server).
 */
export function capacityWarningMessage(plannedStoryPoints: number, capacity: CapacityWarningDetails): string {
  return `Le total prévu (${plannedStoryPoints}) s'écarte de plus de ${capacity.thresholdPercent} % de la capacité moyenne des derniers sprints (${capacity.averageDoneStoryPoints}).`
}
