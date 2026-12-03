import {
  BACKLOG_SORTS,
  PRIORITIES,
  STATUSES,
  type BacklogFilters,
  type Status,
} from '@kanbai/core';
import { Hono } from 'hono';
import { z } from 'zod';
import type { Services } from '@kanbai/forges';
import { validate } from '../validation.js';

/** A repeatable query parameter (`?status=todo&status=in-progress`), as a list of `item`. */
function many<Item extends z.ZodType<unknown, string>>(item: Item) {
  return z
    .union([z.string(), z.array(z.string())])
    .optional()
    .transform((value) => (value === undefined ? [] : typeof value === 'string' ? [value] : value))
    .pipe(z.array(item));
}

/** An empty value stands for "none": `?assignee=` matches the unassigned tasks. */
const orNone = z.string().transform((value) => (value === '' ? null : value));
const flag = z.enum(['true', 'false']).transform((value) => value === 'true');
const sprintNumber = z
  .string()
  .regex(/^[1-9]\d*$/, 'Expected a sprint number (1, 2, …).')
  .transform(Number);

/** Filters of the backlog and of the Kanban, as query parameters. */
export const taskFilterShape = {
  repo: many(z.string().min(1)),
  type: many(orNone),
  priority: many(z.enum(PRIORITIES)),
  status: many(z.enum(STATUSES)),
  assignee: many(orNone),
  ready: many(flag),
  blocked: many(flag),
  anomalies: many(flag),
};

type TaskFilterQuery = z.output<z.ZodObject<typeof taskFilterShape>>;

/** The service filters of a validated `taskFilterShape` query. */
export function taskFilters(query: TaskFilterQuery): BacklogFilters {
  return {
    repo: query.repo,
    type: query.type,
    priority: query.priority,
    status: query.status,
    assignee: query.assignee,
    ready: query.ready,
    blocked: query.blocked,
    // The last value wins when the parameter is repeated.
    anomaliesOnly: query.anomalies.at(-1) ?? false,
  };
}

/** Statuses of open tasks: closed ones (`done`, `abandoned`) are not in the backlog. */
const BACKLOG_STATUSES = ['todo', 'in-progress'] as const satisfies readonly Status[];

const backlogQuery = z.strictObject({
  ...taskFilterShape,
  status: many(z.enum(BACKLOG_STATUSES)),
  sprint: many(sprintNumber),
  sort: z.enum(BACKLOG_SORTS).default('priority'),
});

/** `/api/backlog`: open tasks of every followed repository, filtered, sorted (backlog order by default). */
export function backlogRoutes(services: Services) {
  return new Hono().get('/', validate('query', backlogQuery), async (c) => {
    const query = c.req.valid('query');
    const filters: BacklogFilters = { ...taskFilters(query), sprint: query.sprint };
    const { items, warnings } = await services.taskReads.listBacklog(filters, query.sort);
    return c.json({ items, warnings });
  });
}
