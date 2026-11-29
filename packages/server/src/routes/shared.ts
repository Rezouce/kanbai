import type { Refusal, RepoRef } from '@kanbai/core';
import { normalizeHost } from '@kanbai/forges';
import { refuse } from '../errors.js';
import type { Services } from '../services.js';

/**
 * The followed repository at `host` and `path`, as the configuration spells it. Hosts and paths
 * compare case-insensitively. Refused with `not-followed` (409) when no followed repository
 * matches: the forge kind of a repository is only known once it is followed.
 */
export async function followedRepo(
  services: Services,
  host: string,
  path: string,
): Promise<RepoRef> {
  const wantedHost = normalizeHost(host);
  const wantedPath = trimSlashes(path);
  const { repos } = await services.config.read();
  const repo = repos.find(
    (candidate) =>
      normalizeHost(candidate.host) === wantedHost &&
      trimSlashes(candidate.path).toLowerCase() === wantedPath.toLowerCase(),
  );
  if (repo === undefined) {
    return refuse({
      ok: false,
      code: 'not-followed',
      message: `${wantedHost}/${wantedPath} is not followed. Follow it first.`,
      details: { repo: { host: wantedHost, path: wantedPath } },
    });
  }
  return repo;
}

/** The success of a service result. A refusal is thrown, for the error handler to answer it. */
export function unwrap<Result extends { readonly ok: boolean }>(
  result: Result,
): Extract<Result, { readonly ok: true }> {
  if (!result.ok) {
    refuse(result as unknown as Refusal<string, unknown>);
  }
  return result as Extract<Result, { readonly ok: true }>;
}

function trimSlashes(path: string): string {
  return path.trim().replace(/^\/+|\/+$/g, '');
}

/** The success of a service result without its `ok` field, as a response body. */
export function successBody<Result extends { readonly ok: boolean }>(
  result: Result,
): Omit<Extract<Result, { readonly ok: true }>, 'ok'> {
  const { ok, ...body } = unwrap(result);
  void ok;
  return body;
}
