import {
  REPORT_EXPORT_COLUMNS,
  SPRINT_START_WARNING_CODES,
  STATUSES,
  activeSprintOf,
  formatReportForConfluence,
  repoName,
  type MeetingReportFilters,
  type SprintClosingEntry,
  type SprintSelection,
  type SprintsWithTotalsResult,
  type TaskRef,
} from '@kanbai/core';
import { Hono } from 'hono';
import { z } from 'zod';
import type { Services } from '@kanbai/forges';
import { validate } from '../validation.js';
import { taskFilterShape, taskFilters } from './backlog.js';
import { successBody } from '../errors.js';
import { filterRepos, followedRepo } from './shared.js';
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
  /** Codes of the preview warnings the user confirmed. */
  confirmations: z.array(z.enum(SPRINT_START_WARNING_CODES)).optional(),
});

const taskRefBody = z.strictObject(taskBody);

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

/** `?totals=true` adds the story points totals of each sprint, read from its meeting report. */
const listQuery = z.strictObject({ totals: z.enum(['true', 'false']).optional() });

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

/**
 * `/api/sprints`: sprints, the start, the addition, removal and closing of the active sprint, the
 * next sprint queue, reports.
 */
export function sprintRoutes(services: Services) {
  const { sprints } = services;

  const taskRef = async (task: z.output<typeof taskRefBody>): Promise<TaskRef> => ({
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
    .get('/', validate('query', listQuery), async (c) => {
      let read: SprintsWithTotalsResult;
      if (c.req.valid('query').totals === 'true') {
        read = await sprints.listSprintsWithTotals();
      } else {
        const list = await sprints.listSprints();
        read = { ...list, sprints: list.sprints.map((sprint) => ({ ...sprint, totals: null })) };
      }
      return c.json({
        sprints: read.sprints,
        activeSprint: activeSprintOf(read.sprints)?.number ?? null,
        warnings: read.warnings,
        repoWarnings: read.repoWarnings,
      });
    })
    .get('/active', validate('query', activeQuery), async (c) => {
      const filters = await taskFilters(services, c.req.valid('query'));
      return c.json(successBody(await sprints.sprintBoard(undefined, filters)));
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
          ...(body.confirmations === undefined ? {} : { confirmations: body.confirmations }),
        }),
      );
      return c.json(started, 201);
    })
    .post('/active/tasks', validate('json', taskRefBody), async (c) => {
      const added = successBody(
        await sprints.addToActiveSprint(await taskRef(c.req.valid('json'))),
      );
      return c.json(added);
    })
    .delete('/active/tasks', validate('json', taskRefBody), async (c) => {
      const removed = successBody(
        await sprints.removeFromActiveSprint(await taskRef(c.req.valid('json'))),
      );
      return c.json(removed);
    })
    .post('/next/tasks', validate('json', taskRefBody), async (c) => {
      const queued = successBody(await sprints.addToNextSprint(await taskRef(c.req.valid('json'))));
      return c.json(queued);
    })
    .delete('/next/tasks', validate('json', taskRefBody), async (c) => {
      const unqueued = successBody(
        await sprints.removeFromNextSprint(await taskRef(c.req.valid('json'))),
      );
      return c.json(unqueued);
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
  const [repo] = await filterRepos(services, query.repo === undefined ? [] : [query.repo]);
  return {
    ...(repo === undefined ? {} : { repo }),
    ...(query.type === undefined ? {} : { type: query.type }),
    ...(query.assignee === undefined ? {} : { assignee: query.assignee }),
    ...(query.status === undefined ? {} : { statusAtEnd: query.status }),
  };
}

/** `/api/capacity`: Done SP of the last closed sprints, planned and Not planned apart. */
export function capacityRoutes(services: Services) {
  return new Hono().get('/', async (c) => c.json(await services.sprints.capacityHistory()));
}
