import { normalizeHost } from './host.js';

/** Where a repository lives: its host and its path on that host (`acme/api`, `group/sub/web`). */
export interface RepoLocation {
  host: string;
  path: string;
}

export class InvalidRepoUrlError extends Error {
  override readonly name = 'InvalidRepoUrlError';

  constructor(readonly input: string) {
    super(
      `Not a repository URL: "${input}". Expected e.g. https://github.com/acme/api, git@github.com:acme/api.git or gitlab.example.com/group/sub/web.`,
    );
  }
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
    rawPath = decodeURIComponent(url.pathname);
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
  if (!looksLikeHost || segments.length < 2 || !segments.every((s) => SEGMENT.test(s))) {
    throw new InvalidRepoUrlError(input);
  }
  return { host, path: segments.join('/') };
}
