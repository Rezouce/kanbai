import type { RouterHistory } from 'vue-router';
import { z } from 'zod';

const closedSprint = z.object({ title: z.string(), number: z.int().positive() });

/** Consumes the notice from this navigation so reopening the same entry does not show it again. */
export function takeClosedSprint(history: RouterHistory): z.infer<typeof closedSprint> | null {
  const parsed = closedSprint.safeParse(history.state['closedSprint']);
  if (!parsed.success) return null;
  history.replace(history.location, { closedSprint: null });
  return parsed.data;
}
