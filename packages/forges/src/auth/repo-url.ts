import { isForgeHost } from '@kanbai/core';
import { normalizeHost } from './host.js';

/** Where a repository lives: its host and its path on that host (`acme/api`, `group/sub/web`). */
export interface RepoLocation {
  host: string;
  path: string;
}

export class InvalidRepoUrlError extends Error {
  override readonly name = 'InvalidRepoUrlError';
  /** The input, with any credentials replaced by `***`. */
  readonly input: string;

  constructor(input: string) {
    const shown = redactCredentials(input.trim());
    super(
      `Not a repository URL: "${shown}". Expected e.g. https://github.com/acme/api, git@github.com:acme/api.git or gitlab.example.com/group/sub/web.`,
    );
    this.input = shown;
  }
}

/**
 * Replaces the user info of a URL (`https://oauth2:glpat-…@host/…`, `glpat-…@host/…`) with `***`,
 * so a token pasted inside a clone URL never reaches an error message. The usual SSH user `git`
 * is kept.
 */
function redactCredentials(input: string): string {
  const scheme = /^[a-z][a-z0-9+.-]*:\/\//i.exec(input)?.[0] ?? '';
  const rest = input.slice(scheme.length);
  const firstSlash = rest.indexOf('/');
  const authority = firstSlash === -1 ? rest : rest.slice(0, firstSlash);
  const at = authority.lastIndexOf('@');
  if (at === -1 || authority.slice(0, at) === 'git') {
    return input;
  }
  return `${scheme}***${rest.slice(at)}`;
}

/** `git@host:path` (scp-like SSH syntax, no scheme). */
const SCP_LIKE = /^[^@/\s]+@([^:/\s]+):(.+)$/;
const SCHEME = /^[a-z][a-z0-9+.-]*:\/\//i;
const SEGMENT = /^[A-Za-z0-9_.-]+$/;

/**
 * Parses what a user pastes to follow a repository:
 *
 * - `https://github.com/acme/api` (also `http://`, credentials, query and fragment ignored);
 * - `git@github.com:acme/api.git` and `ssh://git@host[:port]/path.git` (the SSH port is dropped);
 * - `gitlab.example.com/group/sub/web` (no scheme).
 *
 * A trailing `.git` and trailing slashes are removed. Nested GitLab groups are kept. A web page
 * inside the repository is cut back to the repository: after `/-/` (GitLab), or after the second
 * segment on github.com, where a repository path is always `owner/name`.
 */
export function parseRepoUrl(input: string): RepoLocation {
  const trimmed = input.trim();
  let host: string;
  let rawPath: string;

  const scp = SCHEME.test(trimmed) ? null : SCP_LIKE.exec(trimmed);
  if (scp) {
    host = scp[1] ?? '';
    rawPath = scp[2] ?? '';
  } else {
    let url: URL;
    try {
      url = new URL(SCHEME.test(trimmed) ? trimmed : `https://${trimmed}`);
    } catch {
      throw new InvalidRepoUrlError(input);
    }
    if (!['http:', 'https:', 'ssh:', 'git+ssh:'].includes(url.protocol)) {
      throw new InvalidRepoUrlError(input);
    }
    // The port of an SSH URL is the SSH port, not the port of the web host.
    host = url.protocol === 'http:' || url.protocol === 'https:' ? url.host : url.hostname;
    try {
      rawPath = decodeURIComponent(url.pathname);
    } catch {
      // A malformed percent sequence (`/acme/100%`).
      throw new InvalidRepoUrlError(input);
    }
  }

  host = normalizeHost(host);
  let segments = rawPath.split('/').filter((segment) => segment !== '');
  const gitlabSeparator = segments.indexOf('-');
  if (gitlabSeparator !== -1) {
    segments = segments.slice(0, gitlabSeparator);
  }
  if (host === 'github.com') {
    segments = segments.slice(0, 2);
  }
  const last = segments.at(-1);
  if (last !== undefined && last.toLowerCase().endsWith('.git')) {
    segments[segments.length - 1] = last.slice(0, -'.git'.length);
  }

  // `acme/api` alone is not a URL: without a dot or a port, `acme` is not a host.
  const looksLikeHost = host.includes('.') || host.includes(':') || host === 'localhost';
  if (
    !looksLikeHost ||
    !isForgeHost(host) ||
    segments.length < 2 ||
    !segments.every((s) => SEGMENT.test(s))
  ) {
    throw new InvalidRepoUrlError(input);
  }
  return { host, path: segments.join('/') };
}
