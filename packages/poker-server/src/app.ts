import { compress } from 'hono/compress';
import { bodyLimit } from 'hono/body-limit';
import { HTTPException } from 'hono/http-exception';
import { createAccess } from './access.js';
import { roomEvents, visibleState } from './events.js';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { serveStatic } from '@hono/node-server/serve-static';
import { zValidator } from '@hono/zod-validator';
import { Hono, type Context, type MiddlewareHandler } from 'hono';
import { z, ZodError, type ZodType } from 'zod';
import { KanbaiError, type KanbaiClient } from './kanbai.js';
import {
  AVATARS,
  DECK,
  EMOTES,
  MAX_QUEUED_AT_ONCE,
  MAX_REASON_LENGTH,
  MAX_REASON_SENTENCES,
  MAX_ROOM_NAME_LENGTH,
  PRIORITIES,
  THROWABLES,
  TIMER_SECONDS,
  type DetailsState,
  type ErrorBody,
  type InviteResponse,
  type JoinResponse,
  type SeatResponse,
  type TaskSummary,
} from './protocol.js';
import { RoomRefusal, type Room } from './room.js';

export interface PokerAppOptions {
  readonly room: Room;
  readonly kanbai: KanbaiClient;
  /** Shared with the local KanbAI launcher to authenticate single-use tickets. */
  readonly hostKey: string;
  /** The link the team opens, shown to the facilitator to share. */
  readonly teamUrl?: string | null;
  readonly staticDir?: string;
}

/** A DNS name or a bracketed IPv6 address, as KanbAI follows them, with an optional port. */
const HOST =
  /^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])(?::\d{1,5})?$/i;

const taskSchema = z.object({
  ref: z.string().min(1).max(300),
  host: z.string().regex(HOST),
  // `.` and `..` would move the request KanbAI receives out of `/api/tasks/`.
  path: z
    .string()
    .regex(/^[\w.-]+(\/[\w.-]+)+$/)
    .refine((path) => path.split('/').every((segment) => segment !== '.' && segment !== '..')),
  number: z.number().int().positive(),
  title: z.string().max(1000),
  // Every player opens it: `javascript:` or `data:` would run in their page.
  url: z.url({ protocol: /^https?$/ }),
  type: z.string().nullable(),
  priority: z.string(),
  estimate: z.number().nullable(),
  missingStoryPoints: z.boolean(),
});

const nameSchema = z.string().min(1).max(60);
const editSchema = z.object({
  /** The task the edit was made on: refused when the table has moved on since. */
  ref: z.string(),
  title: z.string().max(1000).optional(),
  description: z.string().max(100_000).optional(),
  definitionOfDone: z.string().max(20_000).optional(),
  type: z.string().max(100).optional(),
  priority: z.enum(PRIORITIES).optional(),
  base: z.object({
    title: z.string(),
    description: z.string(),
    definitionOfDone: z.string().nullable(),
    type: z.string().nullable(),
    priority: z.string(),
  }),
});

/** Every host command names the round it was sent for: a late one must not act on the next. */
const roundSchema = z.object({ round: z.number().int() });

function summaryOf(task: TaskSummary): TaskSummary {
  const { ref, host, path, number, title, url, type, priority, estimate, missingStoryPoints } =
    task;
  return { ref, host, path, number, title, url, type, priority, estimate, missingStoryPoints };
}

const avatarSchema = z.enum(AVATARS);

function json<T extends ZodType>(schema: T) {
  return zValidator('json', schema, (result, c) => {
    if (!result.success)
      return errorResponse(c, 400, 'invalid-request', 'The request does not match.');
  });
}

function roundChanged(c: Context) {
  return errorResponse(c, 409, 'round-changed', 'The table has moved to another round.');
}

function errorResponse(
  c: Context,
  status: 400 | 401 | 403 | 404 | 409 | 413 | 422 | 429 | 500 | 502,
  code: string,
  message: string,
) {
  return c.json<ErrorBody>({ error: { code, message } }, status);
}

export function createPokerApp(options: PokerAppOptions) {
  const { room, kanbai } = options;
  const access = createAccess(options.hostKey, options.teamUrl);
  const events = roomEvents(room);
  let detailsRequest = 0;
  let deciding = false;
  let detailsRef: string | null = null;

  /** `fresh` reads past KanbAI's cache: after a refusal, the cached issue may be the stale one. */
  async function loadDetails(fresh = false): Promise<void> {
    const request = ++detailsRequest;
    const task = room.currentTask();
    if (task === null) {
      room.setDetails(null);
      return;
    }
    room.setDetails({ ref: task.ref, details: null, loading: true, error: null });
    try {
      const details = await kanbai.getTaskDetails(task, { fresh });
      if (request !== detailsRequest || room.currentTask()?.ref !== task.ref) return;
      room.updateTask(summaryOf(details));
      room.setDetails({ ref: task.ref, details, loading: false, error: null });
    } catch (error) {
      if (request !== detailsRequest || room.currentTask()?.ref !== task.ref) return;
      const message = error instanceof KanbaiError ? error.message : 'The issue could not be read.';
      room.setDetails({ ref: task.ref, details: null, loading: false, error: message });
    }
  }

  room.subscribe((event) => {
    if (event.type !== 'state') return;
    const ref = event.snapshot.task?.ref ?? null;
    if (ref === detailsRef) return;
    detailsRef = ref;
    void loadDetails();
  });

  const playerToken = (c: Context) => access.seat(c);

  const hostOnly: MiddlewareHandler = async (c, next) => {
    if (!access.isHost(c)) {
      return errorResponse(c, 403, 'not-host', 'Open Scrum poker from KanbAI to facilitate.');
    }
    await next();
  };

  const app = new Hono()
    .use('*', access.protect)
    .use('/api/*', bodyLimit({ maxSize: 1024 * 1024 }))
    .onError((error, c) => {
      if (error instanceof RoomRefusal) {
        const status =
          error.code === 'unknown-player' || error.code === 'seat-expired'
            ? 401
            : error.code === 'slow-down'
              ? 429
              : error.code === 'invalid-reason' || error.code === 'reason-not-allowed'
                ? 400
                : 409;
        return errorResponse(c, status, error.code, error.message);
      }
      if (error instanceof KanbaiError) {
        const status = error.status >= 400 && error.status < 500 ? 422 : 502;
        return errorResponse(c, status, error.code, error.message);
      }
      if (error instanceof HTTPException) {
        // Body limit (413) and unreadable JSON (400): the client's mistake, not the room's.
        return error.status === 413
          ? errorResponse(c, 413, 'too-large', 'The request is too large.')
          : errorResponse(c, 400, 'invalid-request', 'The request does not match.');
      }
      if (error instanceof ZodError) {
        return errorResponse(c, 502, 'kanbai-error', 'KanbAI answered something unexpected.');
      }
      console.error(error);
      return errorResponse(c, 500, 'internal-error', 'Something went wrong.');
    })
    .get('/api/health', (c) => c.json({ ok: true }))
    .get('/api/state', (c) => {
      const token = playerToken(c);
      room.seen(token);
      return c.json(visibleState(room, token));
    })
    .get('/api/seat', (c) => c.json<SeatResponse>(room.seat(playerToken(c))))
    .get('/api/details', (c) => {
      room.seat(playerToken(c));
      return c.json<DetailsState | null>(room.currentDetails());
    })
    .post('/api/launch', json(z.object({ ticket: z.string().max(200) })), (c) => {
      if (!access.launch(c, c.req.valid('json').ticket))
        return errorResponse(c, 403, 'invalid-launch', 'Open Scrum poker from KanbAI again.');
      return c.body(null, 204);
    })
    .post('/api/invite', json(z.object({ ticket: z.string().max(200) })), (c) => {
      const invite = access.inviteFor(c.req.valid('json').ticket);
      if (invite === null)
        return errorResponse(
          c,
          403,
          'invalid-invite-ticket',
          'Ask the KanbAI running on this machine for a new invitation.',
        );
      return c.json<InviteResponse>({ invite });
    })
    .get('/api/host/session', (c) => c.json({ host: access.isHost(c) }))
    .post(
      '/api/join',
      json(
        z.object({
          name: nameSchema,
          avatar: avatarSchema.optional(),
          ai: z.boolean().optional(),
          invite: z.string().optional(),
        }),
      ),
      (c) => {
        const { name, avatar, ai, invite } = c.req.valid('json');
        if (!access.admitted(invite))
          return errorResponse(
            c,
            403,
            'invite-required',
            'Ask the facilitator for the current team link.',
          );
        const current = room.playerIdOf(playerToken(c));
        if (current) return c.json<JoinResponse>({ playerId: current });
        const joined = room.join(name, avatar, ai);
        access.setSeat(c, joined.token);
        return c.json<JoinResponse>({ playerId: joined.playerId });
      },
    )
    .get('/api/events', (c) => events(c, playerToken(c)))
    .post(
      '/api/profile',
      json(
        z.object({
          name: nameSchema.optional(),
          avatar: avatarSchema.optional(),
          spectator: z.boolean().optional(),
        }),
      ),
      (c) => {
        room.updateProfile(playerToken(c), c.req.valid('json'));
        return c.body(null, 204);
      },
    )
    .post(
      '/api/vote',
      zValidator(
        'json',
        z.object({
          card: z.enum(DECK).nullable(),
          // Checked by the room, which knows whether the player is an AI. The bound only keeps
          // huge bodies out.
          reason: z
            .string()
            .max(MAX_REASON_LENGTH * 10)
            .optional(),
          /** The round the card was chosen in: refused once the table has moved on. */
          round: z.number().int().positive(),
        }),
        (result, c) => {
          if (result.success) return;
          if (result.error.issues.some((issue) => issue.path[0] === 'reason')) {
            return errorResponse(
              c,
              400,
              'invalid-reason',
              `Keep the explanation to ${String(MAX_REASON_LENGTH)} characters and ${String(MAX_REASON_SENTENCES)} sentences at most.`,
            );
          }
          return errorResponse(c, 400, 'invalid-request', 'The request does not match.');
        },
      ),
      (c) => {
        const { card, reason, round } = c.req.valid('json');
        room.vote(playerToken(c), card, reason, round);
        return c.body(null, 204);
      },
    )
    .post(
      '/api/react',
      json(z.object({ to: z.string().max(20), emoji: z.enum(THROWABLES) })),
      (c) => {
        const { to, emoji } = c.req.valid('json');
        room.react(playerToken(c), to, emoji);
        return c.body(null, 204);
      },
    )
    .post('/api/emote', json(z.object({ emoji: z.enum(EMOTES) })), (c) => {
      room.emote(playerToken(c), c.req.valid('json').emoji);
      return c.body(null, 204);
    })
    .post('/api/leave', (c) => {
      room.leave(playerToken(c));
      access.setSeat(c, '');
      return c.body(null, 204);
    })
    // Before `hostOnly`: a facilitator whose session expired or was replaced must still be able
    // to leave. `logout` ends the session only when the cookie still holds it.
    .post('/api/host/logout', (c) => {
      access.logout(c);
      return c.body(null, 204);
    })
    .use('/api/host/*', hostOnly)
    .get('/api/host/check', (c) => c.body(null, 204))
    .get('/api/host/info', (c) => c.json({ teamUrl: access.teamLink(c) }))
    .get('/api/host/queue', (c) => c.json({ queue: room.snapshot().queue }))
    .post('/api/host/rotate', (c) => {
      access.rotate();
      return c.json({ teamUrl: access.teamLink(c) });
    })
    .get('/api/host/tasks', async (c) => c.json({ tasks: await kanbai.listTasks() }))
    .post(
      '/api/host/open',
      json(
        z.object({
          name: z
            .string()
            .min(1)
            .max(MAX_ROOM_NAME_LENGTH * 2),
        }),
      ),
      (c) => {
        room.open(c.req.valid('json').name);
        return c.body(null, 204);
      },
    )
    .post('/api/host/close', (c) => {
      room.close();
      access.rotate();
      access.logout(c);
      access.setSeat(c, '');
      return c.body(null, 204);
    })
    .post(
      '/api/host/timer',
      json(
        roundSchema.extend({
          seconds: z.union(TIMER_SECONDS.map((seconds) => z.literal(seconds))),
        }),
      ),
      (c) => {
        if (c.req.valid('json').round !== room.snapshot().round) return roundChanged(c);
        room.startTimer(c.req.valid('json').seconds);
        return c.body(null, 204);
      },
    )
    .post('/api/host/details', json(editSchema), async (c) => {
      const task = room.currentTask();
      if (task === null) {
        return errorResponse(c, 409, 'no-task', 'Pick a task first.');
      }
      const edit = c.req.valid('json');
      if (edit.ref !== task.ref) {
        return errorResponse(c, 409, 'task-changed', 'The table has moved on to another task.');
      }
      const definitionOfDone = edit.definitionOfDone
        ?.split(/\r?\n/)
        .map((line) => line.trim())
        .filter((line) => line !== '');
      const contentChanged =
        edit.title !== undefined ||
        edit.description !== undefined ||
        definitionOfDone !== undefined;
      try {
        // Type and priority are labels: KanbAI writes them without a base. Read the issue past
        // the cache and refuse when someone changed them since the edit started, unless they
        // already hold the value this edit sets.
        if (edit.type !== undefined || edit.priority !== undefined) {
          const current = await kanbai.getTaskDetails(task, { fresh: true });
          const stale = [
            ...(edit.type !== undefined &&
            current.type !== edit.base.type &&
            current.type !== edit.type
              ? ['type']
              : []),
            ...(edit.priority !== undefined &&
            current.priority !== edit.base.priority &&
            current.priority !== edit.priority
              ? ['priority']
              : []),
          ];
          if (stale.length > 0) {
            return errorResponse(
              c,
              422,
              'content-changed',
              `The ${stale.join(' and ')} of ${task.ref} changed on the forge since you read it. Read the task again, then make your change on what it has now.`,
            );
          }
        }
        // Content before labels: KanbAI refuses stale content, and a refused edit then writes
        // nothing. If a label write fails after the content, the same save can be sent again for
        // a title or description, which KanbAI takes when it already holds the new value.
        if (contentChanged) {
          await kanbai.editContent(task, {
            title: edit.title,
            description: edit.description,
            definitionOfDone,
            base: {
              title: edit.base.title,
              description: edit.base.description,
              definitionOfDone: edit.base.definitionOfDone,
            },
          });
        }
        if (edit.type !== undefined) await kanbai.setType(task, edit.type);
        if (edit.priority !== undefined) await kanbai.setPriority(task, edit.priority);
      } finally {
        await loadDetails(true);
      }
      return c.body(null, 204);
    })
    .post('/api/host/task', json(z.object({ task: taskSchema.nullable() })), (c) => {
      room.startTask(c.req.valid('json').task);
      return c.body(null, 204);
    })
    .post(
      '/api/host/queue',
      json(z.object({ tasks: z.array(taskSchema).max(MAX_QUEUED_AT_ONCE) })),
      (c) => {
        room.enqueue(c.req.valid('json').tasks);
        return c.body(null, 204);
      },
    )
    .post('/api/host/queue/remove', json(z.object({ ref: z.string() })), (c) => {
      room.dequeue(c.req.valid('json').ref);
      return c.body(null, 204);
    })
    .post('/api/host/reveal', json(roundSchema), (c) => {
      if (c.req.valid('json').round !== room.snapshot().round) return roundChanged(c);
      room.reveal();
      return c.body(null, 204);
    })
    .post('/api/host/revote', json(roundSchema), (c) => {
      if (c.req.valid('json').round !== room.snapshot().round) return roundChanged(c);
      room.revote();
      return c.body(null, 204);
    })
    .post('/api/host/next', json(roundSchema), (c) => {
      if (c.req.valid('json').round !== room.snapshot().round) return roundChanged(c);
      room.next();
      return c.body(null, 204);
    })
    .post('/api/host/settings', json(z.object({ autoReveal: z.boolean() })), (c) => {
      room.setAutoReveal(c.req.valid('json').autoReveal);
      return c.body(null, 204);
    })
    .post('/api/host/kick', json(z.object({ playerId: z.string() })), (c) => {
      room.kick(c.req.valid('json').playerId);
      access.rotate();
      return c.body(null, 204);
    })
    .post(
      '/api/host/decide',
      json(
        z.object({ ref: z.string(), round: z.number().int(), points: z.number().min(0).max(1000) }),
      ),
      async (c) => {
        const task = room.currentTask();
        if (task === null) {
          return errorResponse(c, 409, 'no-task', 'Pick a task before deciding.');
        }
        const { ref, points, round } = c.req.valid('json');
        if (round !== room.snapshot().round) return roundChanged(c);
        if (ref !== task.ref) {
          return errorResponse(c, 409, 'task-changed', 'The table has moved on to another task.');
        }
        if (deciding) {
          return errorResponse(c, 409, 'deciding', 'The estimate is being written.');
        }
        deciding = true;
        const session = room.session();
        try {
          const written = await kanbai.setStoryPoints(task, points);
          // A session closed during the write keeps the estimate on the issue, not in its history.
          if (room.session() === session) room.recordDecision(written, points, round);
          return c.json({ task: written });
        } finally {
          deciding = false;
        }
      },
    );

  app.all('/api/*', (c) => errorResponse(c, 404, 'not-found', 'No such route.'));

  if (options.staticDir !== undefined) {
    const root = path.resolve(options.staticDir);
    app.use('/assets/*', compress(), async (c, next) => {
      await next();
      if (c.res.ok) c.header('Cache-Control', 'public, max-age=31536000, immutable');
    });
    app.use('*', serveStatic({ root }));
    app.get('*', async (c) => {
      if (c.req.path.startsWith('/assets/')) return c.notFound();
      return c.html(await readFile(path.join(root, 'index.html'), 'utf8'));
    });
  }

  return app;
}

export type PokerAppType = ReturnType<typeof createPokerApp>;
