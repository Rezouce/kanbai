import type { Priority, TaskRef, TaskWritten } from '@kanbai/core';
import { Hono } from 'hono';
import { z } from 'zod';
import type { Services } from '../services.js';
import { validate } from '../validation.js';
import { followedRepo, unwrap } from './shared.js';

/**
 * A task in a URL: `/<host>/<repository path>/<issue number>`. The repository path keeps its
 * slashes, so nested GitLab groups need no encoding (`/gitlab.example.com/group/sub/web/7`). The
 * issue number is the last segment before the action, so a repository segment named like an
 * action (`acme/start`) is never read as one.
 */
const TASK = '/:host/:path{.+}/:number{[1-9][0-9]*}';

const taskParam = z.strictObject({
  host: z.string().min(1),
  path: z.string().min(1),
  number: z
    .string()
    .regex(/^[1-9]\d*$/)
    .transform(Number)
    .refine(Number.isSafeInteger, 'The issue number is too large.'),
});

type TaskParam = z.output<typeof taskParam>;

const createBody = z.strictObject({
  repo: z.strictObject({ host: z.string().min(1), path: z.string().min(1) }),
  title: z.string(),
  type: z.string(),
  /** `critical`, `high`, `normal` or `low`. Default `normal`. */
  priority: z.string().optional(),
  description: z.string().optional(),
  definitionOfDone: z.array(z.string()),
  storyPoints: z.number().optional(),
});

const contentBody = z.strictObject({
  title: z.string().optional(),
  description: z.string().optional(),
  definitionOfDone: z.array(z.string()).optional(),
});

const typeBody = z.strictObject({ type: z.string() });
const priorityBody = z.strictObject({ priority: z.string() });
const storyPointsBody = z.strictObject({ storyPoints: z.number().nullable() });
const startBody = z.strictObject({ takeOver: z.boolean().optional() });
const assignBody = z.strictObject({ login: z.string().nullable() });
const reasonBody = z.strictObject({ reason: z.string() });
const commentBody = z.strictObject({ body: z.string() });

/** Body of every write: the task as read back after it, and the warnings of that read. */
function written(result: TaskWritten) {
  return { task: result.task, warnings: result.warnings };
}

/** `/api/tasks`: task detail, creation, edits and workflow actions. */
export function taskRoutes(services: Services) {
  const { taskReads, taskWrites, taskWorkflow } = services;

  const taskRef = async (param: TaskParam): Promise<TaskRef> => ({
    repo: await followedRepo(services, param.host, param.path),
    number: param.number,
  });

  return (
    new Hono()
      .post('/', validate('json', createBody), async (c) => {
        const body = c.req.valid('json');
        const repo = await followedRepo(services, body.repo.host, body.repo.path);
        const result = await taskWrites.createTask({
          repo,
          title: body.title,
          type: body.type,
          definitionOfDone: body.definitionOfDone,
          // The service refuses a value outside `PRIORITIES` with `invalid-priority`.
          ...(body.priority === undefined ? {} : { priority: body.priority as Priority }),
          ...(body.description === undefined ? {} : { description: body.description }),
          ...(body.storyPoints === undefined ? {} : { storyPoints: body.storyPoints }),
        });
        return c.json(written(unwrap(result)), 201);
      })
      .get(TASK, validate('param', taskParam), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        const { task, warnings } = unwrap(await taskReads.getTask(ref));
        return c.json({ task, warnings });
      })
      .patch(TASK, validate('param', taskParam), validate('json', contentBody), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        const body = c.req.valid('json');
        const result = await taskWrites.updateContent(ref, {
          ...(body.title === undefined ? {} : { title: body.title }),
          ...(body.description === undefined ? {} : { description: body.description }),
          ...(body.definitionOfDone === undefined
            ? {}
            : { definitionOfDone: body.definitionOfDone }),
        });
        return c.json(written(unwrap(result)));
      })
      .put(`${TASK}/type`, validate('param', taskParam), validate('json', typeBody), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        const { type } = c.req.valid('json');
        return c.json(written(unwrap(await taskWrites.setType(ref, type))));
      })
      .put(
        `${TASK}/priority`,
        validate('param', taskParam),
        validate('json', priorityBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { priority } = c.req.valid('json');
          // The service refuses a value outside `PRIORITIES` with `invalid-priority`.
          return c.json(written(unwrap(await taskWrites.setPriority(ref, priority as Priority))));
        },
      )
      .put(
        `${TASK}/story-points`,
        validate('param', taskParam),
        validate('json', storyPointsBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { storyPoints } = c.req.valid('json');
          return c.json(written(unwrap(await taskWrites.setStoryPoints(ref, storyPoints))));
        },
      )
      // Workflow actions.
      .post(
        `${TASK}/start`,
        validate('param', taskParam),
        validate('json', startBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { takeOver } = c.req.valid('json');
          const options = takeOver === undefined ? {} : { takeOver };
          return c.json(written(unwrap(await taskWorkflow.start(ref, options))));
        },
      )
      .post(`${TASK}/todo`, validate('param', taskParam), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        return c.json(written(unwrap(await taskWorkflow.moveToTodo(ref))));
      })
      .post(`${TASK}/done`, validate('param', taskParam), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        return c.json(written(unwrap(await taskWorkflow.markDone(ref))));
      })
      .post(`${TASK}/reopen`, validate('param', taskParam), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        return c.json(written(unwrap(await taskWorkflow.reopen(ref))));
      })
      .post(
        `${TASK}/assign`,
        validate('param', taskParam),
        validate('json', assignBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { login } = c.req.valid('json');
          return c.json(written(unwrap(await taskWorkflow.assign(ref, login))));
        },
      )
      .post(
        `${TASK}/block`,
        validate('param', taskParam),
        validate('json', reasonBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { reason } = c.req.valid('json');
          return c.json(written(unwrap(await taskWorkflow.block(ref, reason))));
        },
      )
      .post(`${TASK}/unblock`, validate('param', taskParam), async (c) => {
        const ref = await taskRef(c.req.valid('param'));
        return c.json(written(unwrap(await taskWorkflow.unblock(ref))));
      })
      .post(
        `${TASK}/abandon`,
        validate('param', taskParam),
        validate('json', reasonBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { reason } = c.req.valid('json');
          return c.json(written(unwrap(await taskWorkflow.abandon(ref, reason))));
        },
      )
      .post(
        `${TASK}/comments`,
        validate('param', taskParam),
        validate('json', commentBody),
        async (c) => {
          const ref = await taskRef(c.req.valid('param'));
          const { body } = c.req.valid('json');
          return c.json(written(unwrap(await taskWorkflow.comment(ref, body))), 201);
        },
      )
  );
}
