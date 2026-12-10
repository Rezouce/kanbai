import type { FakeForge, ForgeKind } from '@kanbai/core';
import { Hono } from 'hono';
import { z } from 'zod';
import type { Services } from '@kanbai/forges';
import { validate } from '../validation.js';
import { followedRepo, TASK, taskParam } from './shared.js';

const labelsBody = z.strictObject({
  user: z.string().min(1),
  add: z.array(z.string().min(1)).optional(),
  remove: z.array(z.string().min(1)).optional(),
});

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
    `/tasks${TASK}/labels`,
    validate('param', taskParam),
    validate('json', labelsBody),
    async (c) => {
      const { host, path, number } = c.req.valid('param');
      const { user, add = [], remove = [] } = c.req.valid('json');
      const repo = await followedRepo(services, host, path);
      const forge = fakeForges(repo.forge, repo.host);
      await forge.editAsUser(repo.path, number, user, { addLabels: add, removeLabels: remove });
      services.taskReads.invalidate(repo);
      return c.json({ ok: true as const });
    },
  );
}
