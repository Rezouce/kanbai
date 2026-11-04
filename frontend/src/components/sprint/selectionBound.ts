/** A backlog task as seen by the sprint task selection. */
export interface SelectableTask {
  id: number
  readyForWork: boolean
  status: string
}

/**
 * Ids selected by a click on boundId: the tasks from the top down to the bound (included),
 * stopping before the first task not Ready for work; Done tasks are skipped. Empty when the bound
 * is unknown or Done. Mirror of App\Domain\Sprint\SprintSelectionBound (the server is the reference).
 */
export function selectUpTo(items: SelectableTask[], boundId: number): number[] {
  const candidates = items.filter((item) => item.status !== 'done')
  if (!candidates.some((item) => item.id === boundId)) {
    return []
  }

  const selected: number[] = []
  for (const item of candidates) {
    if (!item.readyForWork) {
      break
    }
    selected.push(item.id)
    if (item.id === boundId) {
      break
    }
  }
  return selected
}
