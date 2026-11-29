import type { FakeForge, ForgeKind } from '@kanbai/core';
import { Hono } from 'hono';
import { z } from 'zod';
import type { Services } from '../services.js';
import { validate } from '../validation.js';
import { followedRepo } from './shared.js';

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

const reactionBody = z.strictObject({ user: z.string().min(1) });

/**
 * `/api/fake`: test-only routes that act on the fake forge as another user would on the real
 * one. `createApp` mounts them only in fake mode (`KANBAI_FORGE=fake`); in real mode every path
 * under `/api/fake` is the JSON 404 of unknown API routes.
 */
export function fakeRoutes(
  services: Services,
  fakeForges: (forge: ForgeKind, host: string) => FakeForge,
) {
  return new Hono().post(
    `/tasks${TASK}/reactions`,
    validate('param', taskParam),
    validate('json', reactionBody),
    async (c) => {
      const { host, path, number } = c.req.valid('param');
      const { user } = c.req.valid('json');
      const repo = await followedRepo(services, host, path);
      const forge = fakeForges(repo.forge, repo.host);
      // A 👍 counts only when created strictly after the last content change, which may share
      // its millisecond on the system clock.
      forge.advance(1000);
      await forge.react(repo.path, number, user);
      services.taskReads.invalidate(repo);
      return c.json({ ok: true as const });
    },
  );
}
