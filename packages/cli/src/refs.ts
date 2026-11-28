import type { RepoRef, TaskRef } from '@kanbai/core';
import { InvalidRepoUrlError, parseRepoUrl } from '@kanbai/forges';
import { UsageError, refuse } from './errors.js';

/** `<repo>#<number>`, where `<repo>` is a repository path, prefixed with its host when needed. */
const TASK_REF = /^(.+)#(\d+)$/;

/**
 * Finds the followed repository a command names: its path (`acme/api`), its host and path
 * (`github.com/acme/api`), or a repository URL. Paths and hosts compare case-insensitively.
 * Refused with `not-followed` when no followed repository matches; a usage error when the path
 * alone matches several (the host must then be given).
 */
export function resolveRepo(input: string, followed: readonly RepoRef[]): RepoRef {
  const wanted = normalize(looksLikeUrl(input) ? urlToHostPath(input) : input);
  if (wanted === '') {
    throw new UsageError('invalid-repo', 'The repository is empty. Give its path, e.g. acme/api.');
  }
  const byHost = followed.filter((repo) => normalize(`${repo.host}/${repo.path}`) === wanted);
  const matches =
    byHost.length > 0 ? byHost : followed.filter((repo) => normalize(repo.path) === wanted);
  const [first, ...others] = matches;
  if (first === undefined) {
    refuse({
      ok: false,
      code: 'not-followed',
      message: `${input.trim()} is not followed. Follow it first: kanbai repo add <url>.`,
      details: { repo: input.trim() },
    });
  }
  if (others.length > 0) {
    const names = matches.map((repo) => `${repo.host}/${repo.path}`);
    throw new UsageError(
      'ambiguous-repo',
      `${input.trim()} names several followed repositories: ${names.join(', ')}. Prefix it with its host.`,
      { candidates: names },
    );
  }
  return first;
}

/** Parses a task reference (`acme/api#12`, `gitlab.example.com/group/web#7`) and resolves its repository. */
export function resolveTaskRef(input: string, followed: readonly RepoRef[]): TaskRef {
  const match = TASK_REF.exec(input.trim());
  const number = match === null ? NaN : Number(match[2]);
  if (match?.[1] === undefined || !Number.isSafeInteger(number) || number < 1) {
    throw new UsageError(
      'invalid-ref',
      `Not a task reference: "${input}". Expected <repo-path>#<number>, e.g. acme/api#12.`,
    );
  }
  return { repo: resolveRepo(match[1], followed), number };
}

function looksLikeUrl(input: string): boolean {
  return input.includes('://') || input.includes('@');
}

function urlToHostPath(input: string): string {
  try {
    const { host, path } = parseRepoUrl(input);
    return `${host}/${path}`;
  } catch (error) {
    if (error instanceof InvalidRepoUrlError) {
      throw new UsageError('invalid-repo', error.message);
    }
    throw error;
  }
}

function normalize(text: string): string {
  return text
    .trim()
    .replace(/^\/+|\/+$/g, '')
    .toLowerCase();
}
