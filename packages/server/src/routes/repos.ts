import { FORGE_KINDS } from '@kanbai/core';
import { InvalidRepoUrlError, parseRepoUrl, type RepoLocation } from '@kanbai/forges';
import { Hono } from 'hono';
import { z } from 'zod';
import { refuse } from '../errors.js';
import type { Services } from '../services.js';
import { validate } from '../validation.js';
import { followedRepo, unwrap } from './shared.js';

const followBody = z.strictObject({
  /** What the user pasted: `https://github.com/acme/api`, `git@host:group/web.git`, … */
  url: z.string(),
  /** Required for hosts other than github.com and gitlab.com. */
  forge: z.enum(FORGE_KINDS).optional(),
});

const repoParam = z.strictObject({ host: z.string().min(1), path: z.string().min(1) });

/** `/api/repos`: the followed repositories. */
export function repoRoutes(services: Services) {
  return new Hono()
    .get('/', async (c) => c.json({ repos: await services.repositories.list() }))
    .post('/', validate('json', followBody), async (c) => {
      const { url, forge } = c.req.valid('json');
      const location = parseUrl(url);
      const { repo, rules, alreadyFollowed, labels } = unwrap(
        await services.repositories.follow({
          ...location,
          ...(forge === undefined ? {} : { forge }),
        }),
      );
      return c.json({ repo, rules, alreadyFollowed, labels }, alreadyFollowed ? 200 : 201);
    })
    .delete('/:host/:path{.+}', validate('param', repoParam), async (c) => {
      const { host, path } = c.req.valid('param');
      const followed = await followedRepo(services, host, path);
      const { repo } = unwrap(await services.repositories.unfollow(followed));
      services.taskReads.invalidate(repo);
      return c.json({ repo });
    });
}

function parseUrl(url: string): RepoLocation {
  try {
    return parseRepoUrl(url);
  } catch (error) {
    if (error instanceof InvalidRepoUrlError) {
      return refuse({
        ok: false,
        code: 'invalid-repo-url',
        message: error.message,
        details: { input: error.input },
      });
    }
    throw error;
  }
}
