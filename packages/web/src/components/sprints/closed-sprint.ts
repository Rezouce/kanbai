/** A sprint the closing screen just closed, for the notice of the Backlog it opens next. */
export interface ClosedSprint {
  /** `Sprint 5 · api`. */
  readonly title: string;
  readonly number: number;
}

let closed: ClosedSprint | null = null;

/** Notes the sprint just closed; the next `takeClosedSprint()` returns it. */
export function noteClosedSprint(sprint: ClosedSprint): void {
  closed = sprint;
}

/** The sprint noted as closed, once: later calls return null until another one is noted. */
export function takeClosedSprint(): ClosedSprint | null {
  const sprint = closed;
  closed = null;
  return sprint;
}
