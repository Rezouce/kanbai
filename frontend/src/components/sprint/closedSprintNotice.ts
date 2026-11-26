import { ref } from 'vue'

/**
 * Name of the sprint just closed on the closing page, shown once by the backlog it returns to
 * (« Sprint « … » clôturé »). Taking it clears it, so a later visit of the backlog shows nothing.
 */
const closedSprintName = ref('')

export function announceClosedSprint(name: string): void {
  closedSprintName.value = name
}

export function takeClosedSprintNotice(): string {
  const name = closedSprintName.value
  closedSprintName.value = ''
  return name
}
