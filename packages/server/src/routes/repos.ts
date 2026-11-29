import { FORGE_KINDS, repoName } from '@kanbai/core';
import { InvalidRepoUrlError, parseRepoUrl, type RepoLocation } from '@kanbai/forges';
import { Hono } from 'hono';
import { z } from 'zod';
import { refuse } from '../errors.js';
import type { Services } from '@kanbai/forges';
import { validate } from '../validation.js';
import { followedRepo, unwrap } from './shared.js';

const followBody = z.strictObject({
  /** What the user pasted: `https://github.com/acme/api`, `git@host:group/web.git`, … */
  url: z.string(),
  /** Required for hosts other than github.com and gitlab.com. */
  forge: z.enum(FORGE_KINDS).optional(),
});

const repoParam = z.strictObject({ host: z.string().min(1), path: z.string().min(1) });
/** A blank name or null removes it. */
const renameBody = z.strictObject({ name: z.string().nullable() });

/** `/api/repos`: the followed repositories. */
export function repoRoutes(services: Services) {
  return (
    new Hono()
      .get('/', async (c) => c.json({ repos: await services.repositories.list() }))
      // The display names only, from the configuration: no forge read, for every screen.
      .get('/names', async (c) => {
        const config = await services.config.read();
        const names = config.repos.flatMap((repo) => {
          const name = repoName(config, repo);
          return name === null ? [] : [{ host: repo.host, path: repo.path, name }];
        });
        return c.json({ names });
      })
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
      .patch(
        '/:host/:path{.+}',
        validate('param', repoParam),
        validate('json', renameBody),
        async (c) => {
          const { host, path } = c.req.valid('param');
          const followed = await followedRepo(services, host, path);
          const { repo, name } = unwrap(
            await services.repositories.rename(followed, c.req.valid('json').name),
          );
          return c.json({ repo, name });
        },
      )
      .delete('/:host/:path{.+}', validate('param', repoParam), async (c) => {
        const { host, path } = c.req.valid('param');
        const followed = await followedRepo(services, host, path);
        const { repo } = unwrap(await services.repositories.unfollow(followed));
        services.taskReads.invalidate(repo);
        return c.json({ repo });
      })
  );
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
