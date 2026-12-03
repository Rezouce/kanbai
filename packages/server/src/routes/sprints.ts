import {
  REPORT_EXPORT_COLUMNS,
  STATUSES,
  formatReportForConfluence,
  repoName,
  uniqueRepoWarnings,
  type MeetingReportFilters,
  type RepoRef,
  type SprintClosingEntry,
  type SprintSelection,
  type TaskRef,
} from '@kanbai/core';
import { normalizeHost } from '@kanbai/forges';
import { Hono } from 'hono';
import { z } from 'zod';
import { refuse } from '../errors.js';
import type { Services } from '@kanbai/forges';
import { validate } from '../validation.js';
import { taskFilterShape, taskFilters } from './backlog.js';
import { followedRepo, successBody } from './shared.js';
import { createBody, createRequest } from './tasks.js';

/** A sprint in a URL: its number, a positive integer. */
const SPRINT = '/:number{[1-9][0-9]*}';

const sprintParam = z.strictObject({
  number: z
    .string()
    .regex(/^[1-9]\d*$/)
    .transform(Number)
    .refine(Number.isSafeInteger, 'The sprint number is too large.'),
});

const sprintNumber = z.number().int().positive();
const repoBody = z.strictObject({ host: z.string().min(1), path: z.string().min(1) });
const taskBody = { repo: repoBody, number: z.number().int().positive() };

const startBody = z.strictObject({
  selections: z.array(z.strictObject({ ...taskBody, plannedSp: z.number().nullable() })),
  /** Continue a start that stopped half way (`sprint-start-incomplete`). */
  resume: sprintNumber.optional(),
});

const confirmedStartBody = startBody.extend({
  confirmations: z
    .strictObject({
      withoutStoryPoints: z.literal(true).optional(),
      capacityDeviation: z.literal(true).optional(),
    })
    .optional(),
});

const addBody = z.strictObject(taskBody);

const closeBody = z.strictObject({
  entries: z.array(
    z.strictObject({
      ...taskBody,
      doneSp: z.number().nullable(),
      remainingSp: z.number().nullable(),
      comment: z.string().nullable().optional(),
    }),
  ),
  /** Hours spent on tasks, replacing the hours tracked (a pause forgotten). */
  hours: z.array(z.strictObject({ ...taskBody, hours: z.number() })).optional(),
  /** The sprint the entries were made for. Refused with `sprint-mismatch` when another is active. */
  sprint: sprintNumber.optional(),
  acceptCorruptedRecords: z.literal(true).optional(),
});

const activeQuery = z.strictObject(taskFilterShape);

/** An empty value stands for "none": `?assignee=` keeps the unassigned tasks. */
const orNone = z
  .string()
  .optional()
  .transform((value) => (value === '' ? null : value));

const reportQuery = z.strictObject({
  repo: z.string().min(1).optional(),
  type: orNone,
  assignee: orNone,
  status: z.enum(STATUSES).optional(),
});

/** The report filters, and the column the exported rows are sorted on (`order=desc` to reverse). */
const exportQuery = reportQuery.extend({
  sort: z.enum(REPORT_EXPORT_COLUMNS).optional(),
  order: z.enum(['asc', 'desc']).optional(),
});

/** `/api/sprints`: sprints, the start, the addition and the closing of the active sprint, reports. */
export function sprintRoutes(services: Services) {
  const { sprints, taskReads } = services;

  const taskRef = async (task: z.output<typeof addBody>): Promise<TaskRef> => ({
    repo: await followedRepo(services, task.repo.host, task.repo.path),
    number: task.number,
  });

  const selectionsOf = (body: z.output<typeof startBody>): Promise<SprintSelection[]> =>
    Promise.all(
      body.selections.map(async (selection) => ({
        ref: await taskRef(selection),
        plannedSp: selection.plannedSp,
      })),
    );

  const entriesOf = (body: z.output<typeof closeBody>): Promise<SprintClosingEntry[]> =>
    Promise.all(
      body.entries.map(async (entry) => ({
        ref: await taskRef(entry),
        doneSp: entry.doneSp,
        remainingSp: entry.remainingSp,
        ...(entry.comment === undefined ? {} : { comment: entry.comment }),
      })),
    );

  const closeRequest = async (body: z.output<typeof closeBody>) => ({
    entries: await entriesOf(body),
    ...(body.hours === undefined
      ? {}
      : {
          hours: await Promise.all(
            body.hours.map(async (entry) => ({ ref: await taskRef(entry), hours: entry.hours })),
          ),
        }),
    ...(body.sprint === undefined ? {} : { sprint: body.sprint }),
    ...(body.acceptCorruptedRecords === undefined ? {} : { acceptCorruptedRecords: true as const }),
  });

  return new Hono()
    .get('/', async (c) => {
      const { sprints: list, warnings, repoWarnings } = await sprints.listSprints();
      return c.json({ sprints: list, warnings, repoWarnings });
    })
    .get('/active', validate('query', activeQuery), async (c) => {
      const filters = taskFilters(c.req.valid('query'));
      // Unreadable repositories are warnings, never an error: the board shows what can be read.
      const read = await sprints.listSprints();
      const sprint = read.sprints.find((candidate) => candidate.state !== 'closed') ?? null;
      if (sprint === null) {
        return c.json({
          sprint: null,
          tasks: [],
          sprintWarnings: read.warnings,
          warnings: read.repoWarnings,
        });
      }
      const tasks = await taskReads.listSprintTasks(sprint.number, filters);
      return c.json({
        sprint,
        tasks: tasks.items,
        sprintWarnings: read.warnings,
        warnings: uniqueRepoWarnings([...read.repoWarnings, ...tasks.warnings]),
      });
    })
    .post('/preview', validate('json', startBody), async (c) => {
      const body = c.req.valid('json');
      const preview = await sprints.previewStart({
        selections: await selectionsOf(body),
        ...(body.resume === undefined ? {} : { resume: body.resume }),
      });
      return c.json(preview);
    })
    .post('/', validate('json', confirmedStartBody), async (c) => {
      const body = c.req.valid('json');
      const started = successBody(
        await sprints.start({
          selections: await selectionsOf(body),
          ...(body.resume === undefined ? {} : { resume: body.resume }),
          ...(body.confirmations === undefined
            ? {}
            : { confirmations: confirmationsOf(body.confirmations) }),
        }),
      );
      return c.json(started, 201);
    })
    .post('/active/tasks', validate('json', addBody), async (c) => {
      const added = successBody(
        await sprints.addToActiveSprint(await taskRef(c.req.valid('json'))),
      );
      return c.json(added);
    })
    .post('/active/tasks/new', validate('json', createBody), async (c) => {
      const request = await createRequest(services, c.req.valid('json'));
      const created = successBody(await sprints.createInActiveSprint(request));
      return c.json(created, 201);
    })
    .get('/active/closing', async (c) => {
      const preparation = successBody(await sprints.prepareClosing());
      return c.json(preparation);
    })
    .post('/active/closing/validate', validate('json', closeBody), async (c) => {
      const request = await closeRequest(c.req.valid('json'));
      const validation = successBody(await sprints.validateClosing(request));
      return c.json(validation);
    })
    .post('/active/close', validate('json', closeBody), async (c) => {
      const request = await closeRequest(c.req.valid('json'));
      const closed = successBody(await sprints.close(request));
      return c.json(closed);
    })
    .get(`${SPRINT}/time`, validate('param', sprintParam), async (c) => {
      const { number } = c.req.valid('param');
      const report = successBody(await sprints.timeReport(number));
      return c.json(report);
    })
    .get(`${SPRINT}/consistency`, validate('param', sprintParam), async (c) => {
      const { number } = c.req.valid('param');
      const consistency = successBody(await sprints.checkConsistency(number));
      return c.json(consistency);
    })
    .get(
      `${SPRINT}/report`,
      validate('param', sprintParam),
      validate('query', reportQuery),
      async (c) => {
        const { number } = c.req.valid('param');
        const filters = await reportFilters(services, c.req.valid('query'));
        const report = successBody(await sprints.meetingReport(number, filters));
        return c.json(report);
      },
    )
    .get(
      `${SPRINT}/report/confluence`,
      validate('param', sprintParam),
      validate('query', exportQuery),
      async (c) => {
        const { number } = c.req.valid('param');
        const query = c.req.valid('query');
        const filters = await reportFilters(services, query);
        const report = successBody(await sprints.meetingReport(number, filters));
        const config = await services.config.read();
        const html = formatReportForConfluence(report.rows, {
          nameOf: (repo) => repoName(config, repo),
          ...(query.sort === undefined
            ? {}
            : { sort: { column: query.sort, descending: query.order === 'desc' } }),
        });
        return c.json({ sprint: report.sprint, team: report.team, html });
      },
    );
}

/** The meeting report filters of a report query. */
async function reportFilters(
  services: Services,
  query: z.output<typeof reportQuery>,
): Promise<MeetingReportFilters> {
  return {
    ...(query.repo === undefined ? {} : { repo: await reportRepo(services, query.repo) }),
    ...(query.type === undefined ? {} : { type: query.type }),
    ...(query.assignee === undefined ? {} : { assignee: query.assignee }),
    ...(query.status === undefined ? {} : { statusAtEnd: query.status }),
  };
}

/** `/api/capacity`: Done SP of the last closed sprints, planned and Not planned apart. */
export function capacityRoutes(services: Services) {
  return new Hono().get('/', async (c) => c.json(await services.sprints.capacityHistory()));
}

/**
 * The followed repository a report filter names: `acme/api`, or `github.com/acme/api` when two
 * followed repositories share the path. Case-insensitive.
 */
async function reportRepo(services: Services, value: string): Promise<RepoRef> {
  const wanted = value.trim().replace(/^\/+|\/+$/g, '');
  const { repos } = await services.config.read();
  const byPath = repos.filter((repo) => repo.path.toLowerCase() === wanted.toLowerCase());
  if (byPath.length > 1) {
    return refuse({
      ok: false,
      code: 'ambiguous-repo',
      message: `Several followed repositories are named ${wanted}. Prefix it with its host: ${byPath
        .map((repo) => `${normalizeHost(repo.host)}/${repo.path}`)
        .join(' or ')}.`,
      details: { repos: byPath },
    });
  }
  const [only] = byPath;
  if (only !== undefined) return only;
  // Not a followed path: the value must be `<host>/<path>`.
  const slash = wanted.indexOf('/');
  return slash < 0
    ? followedRepo(services, '', wanted)
    : followedRepo(services, wanted.slice(0, slash), wanted.slice(slash + 1));
}

/** The confirmations given, without the keys left out. */
function confirmationsOf(given: {
  withoutStoryPoints?: true | undefined;
  capacityDeviation?: true | undefined;
}): { withoutStoryPoints?: true; capacityDeviation?: true } {
  return {
    ...(given.withoutStoryPoints === true ? { withoutStoryPoints: true as const } : {}),
    ...(given.capacityDeviation === true ? { capacityDeviation: true as const } : {}),
  };
}
