import { DEFAULT_REPO_RULES_YAML, parseRepoRules, type RepoRules } from '../config/repo-rules.js';
import type { UserConfigStore } from '../config/user-config.js';
import type { ForgeKind, RepoRef } from '../domain/types.js';
import { ForgeNotFoundError } from '../forge/errors.js';
import type { ForgeClient } from '../forge/forge-client.js';

/** Name of the repository rules file, at the root of the default branch. */
export const REPO_RULES_FILE = '.kanbai.yaml';

/** Forge kind of the public hosts. Any other host needs the forge kind given explicitly. */
export const PUBLIC_FORGE_HOSTS: Readonly<Record<string, ForgeKind>> = {
  'github.com': 'github',
  'gitlab.com': 'gitlab',
};

/** Returns the client of `host`. Tests return the fake forge. */
export type ForgeProvider = (forge: ForgeKind, host: string) => ForgeClient;

/**
 * Creates the KanbAI labels in a repository that was just followed (label provisioning). Must be
 * idempotent: following a repository again runs it again.
 */
export type LabelProvisioner = (
  client: ForgeClient,
  repo: RepoRef,
  rules: RepoRules,
) => Promise<void>;

/** A business refusal, returned instead of thrown so that the server and the CLI can map it. */
export interface Refusal<Code extends string, Details> {
  readonly ok: false;
  readonly code: Code;
  /** English, actionable, shown as is to the user. */
  readonly message: string;
  readonly details: Details;
}

/** The host is not a public one and no forge kind was given. */
export type ForgeRequiredRefusal = Refusal<'forge-required', { readonly host: string }>;

/** The forge kind given does not match the public host. */
export type ForgeMismatchRefusal = Refusal<
  'forge-mismatch',
  { readonly host: string; readonly forge: ForgeKind; readonly expected: ForgeKind }
>;

/** The repository does not exist, or the user cannot see it. */
export type RepoNotFoundRefusal = Refusal<'repo-not-found', { readonly repo: RepoRef }>;

/** The repository has no `.kanbai.yaml` on its default branch. */
export type MissingRulesRefusal = Refusal<
  'missing-rules',
  {
    readonly repo: RepoRef;
    readonly file: typeof REPO_RULES_FILE;
    readonly defaultBranch: string;
    /** Content to commit, `DEFAULT_REPO_RULES_YAML`. */
    readonly defaultRules: string;
  }
>;

/** The repository's `.kanbai.yaml` is invalid. */
export type InvalidRulesRefusal = Refusal<
  'invalid-rules',
  {
    readonly repo: RepoRef;
    readonly file: typeof REPO_RULES_FILE;
    readonly errors: readonly string[];
    /** A valid file to start from, `DEFAULT_REPO_RULES_YAML`. */
    readonly defaultRules: string;
  }
>;

/** The repository is not in the followed list. */
export type NotFollowedRefusal = Refusal<'not-followed', { readonly repo: RepoRef }>;

/** What `follow` is given: the forge kind is required for hosts other than the public ones. */
export interface FollowRequest {
  readonly forge?: ForgeKind;
  readonly host: string;
  readonly path: string;
}

export type FollowResult =
  | {
      readonly ok: true;
      /** The repository as saved, with the path spelled the way the forge returns it. */
      readonly repo: RepoRef;
      readonly rules: RepoRules;
      /**
       * The repository was already followed. The configuration was left unchanged, except when
       * the repository was renamed on the forge: its entry then takes the new path.
       */
      readonly alreadyFollowed: boolean;
    }
  | ForgeRequiredRefusal
  | ForgeMismatchRefusal
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

export type UnfollowResult = { readonly ok: true; readonly repo: RepoRef } | NotFollowedRefusal;

export type GetRulesResult =
  | { readonly ok: true; readonly rules: RepoRules }
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

/** State of the rules of a followed repository, as `list` read them. */
export type RulesStatus =
  | { readonly status: 'ok'; readonly rules: RepoRules }
  | { readonly status: 'missing-rules' }
  | { readonly status: 'invalid-rules'; readonly errors: readonly string[] }
  /** The repository or its rules could not be read: not found, authentication, network. */
  | { readonly status: 'unreachable'; readonly message: string };

export interface FollowedRepository {
  readonly repo: RepoRef;
  readonly rules: RulesStatus;
}

export interface RepositoryServiceOptions {
  readonly config: UserConfigStore;
  readonly forgeProvider: ForgeProvider;
  readonly provisionLabels: LabelProvisioner;
}

/**
 * Followed repositories and their rules. Forge errors other than "not found" (authentication,
 * rate limit, network) are thrown as `ForgeError`; business refusals are returned.
 */
export interface RepositoryService {
  /**
   * Follows a repository. Refuses when the forge kind is unknown, the repository is not found,
   * or its `.kanbai.yaml` is missing or invalid. On success, saves the configuration (unless the
   * repository was already followed), then runs label provisioning.
   */
  follow(request: FollowRequest): Promise<FollowResult>;
  /** Removes a repository from the followed list. */
  unfollow(repo: RepoRef): Promise<UnfollowResult>;
  /** Every followed repository, in configuration order, with its rules read again from the forge. */
  list(): Promise<FollowedRepository[]>;
  /** Rules of a repository, cached in memory until `refresh()`. Refusals are not cached. */
  getRules(repo: RepoRef): Promise<GetRulesResult>;
  /** Clears the rules cache. */
  refresh(): void;
}

export function createRepositoryService(options: RepositoryServiceOptions): RepositoryService {
  const { config, forgeProvider, provisionLabels } = options;
  const rulesCache = new Map<string, RepoRules>();

  return {
    async follow(request) {
      const host = normalizeHost(request.host);
      const path = normalizePath(request.path);
      const expected = PUBLIC_FORGE_HOSTS[host];
      if (request.forge !== undefined && expected !== undefined && request.forge !== expected) {
        return refusal(
          'forge-mismatch',
          `${host} is a ${forgeName(expected)} host, not a ${forgeName(request.forge)} one.`,
          { host, forge: request.forge, expected },
        );
      }
      const forge = request.forge ?? expected;
      if (forge === undefined) {
        return refusal(
          'forge-required',
          `${host} is not a public forge host: say whether it is a GitHub or a GitLab host.`,
          { host },
        );
      }

      const client = forgeProvider(forge, host);
      const read = await readRules(client, { forge, host, path });
      if (!read.ok) {
        return read;
      }
      const { repo, rules } = read;

      const current = await config.read();
      const requested: RepoRef = { forge, host, path };
      const followedAsIs = current.repos.some((followed) => sameRepo(followed, repo));
      // The forge redirects a renamed repository: replace the entry saved under the former path.
      const followedRenamed =
        !followedAsIs && current.repos.some((followed) => sameRepo(followed, requested));
      if (followedRenamed) {
        await config.write({
          ...current,
          repos: current.repos.map((followed) => (sameRepo(followed, requested) ? repo : followed)),
        });
        rulesCache.delete(repoKey(requested));
      } else if (!followedAsIs) {
        await config.write({ ...current, repos: [...current.repos, repo] });
      }
      const alreadyFollowed = followedAsIs || followedRenamed;
      rulesCache.set(repoKey(repo), rules);
      await provisionLabels(client, repo, rules);
      return { ok: true, repo, rules, alreadyFollowed };
    },

    async unfollow(repo) {
      const current = await config.read();
      const followed = current.repos.find((candidate) => sameRepo(candidate, repo));
      if (followed === undefined) {
        return refusal('not-followed', `${describeRepo(repo)} is not followed.`, { repo });
      }
      await config.write({
        ...current,
        repos: current.repos.filter((candidate) => !sameRepo(candidate, repo)),
      });
      rulesCache.delete(repoKey(followed));
      return { ok: true, repo: followed };
    },

    async list() {
      const { repos } = await config.read();
      return Promise.all(
        repos.map(async (repo): Promise<FollowedRepository> => {
          try {
            const read = await readRules(forgeProvider(repo.forge, repo.host), repo);
            return { repo, rules: rulesStatus(read) };
          } catch (error) {
            return {
              repo,
              rules: {
                status: 'unreachable',
                message: error instanceof Error ? error.message : String(error),
              },
            };
          }
        }),
      );
    },

    async getRules(repo) {
      const cached = rulesCache.get(repoKey(repo));
      if (cached !== undefined) {
        return { ok: true, rules: cached };
      }
      const read = await readRules(forgeProvider(repo.forge, repo.host), repo);
      if (!read.ok) {
        return read;
      }
      rulesCache.set(repoKey(repo), read.rules);
      return { ok: true, rules: read.rules };
    },

    refresh() {
      rulesCache.clear();
    },
  };
}

type ReadRulesResult =
  | { readonly ok: true; readonly repo: RepoRef; readonly rules: RepoRules }
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

/** Reads the repository and its `.kanbai.yaml`. Forge errors other than "not found" are thrown. */
async function readRules(client: ForgeClient, requested: RepoRef): Promise<ReadRulesResult> {
  let defaultBranch: string;
  let repo: RepoRef;
  let text: string | null;
  try {
    const found = await client.getRepository(requested.path);
    repo = { ...requested, path: found.path };
    defaultBranch = found.defaultBranch;
    text = await client.readFile(found.path, REPO_RULES_FILE);
  } catch (error) {
    if (error instanceof ForgeNotFoundError) {
      return refusal(
        'repo-not-found',
        `${describeRepo(requested)} does not exist, or your ${forgeName(requested.forge)} account cannot see it.`,
        { repo: requested },
      );
    }
    throw error;
  }

  if (text === null) {
    return refusal(
      'missing-rules',
      `${describeRepo(repo)} has no ${REPO_RULES_FILE}. Commit this file at the root of its default branch (${defaultBranch}), then follow it again.`,
      { repo, file: REPO_RULES_FILE, defaultBranch, defaultRules: DEFAULT_REPO_RULES_YAML },
    );
  }
  const parsed = parseRepoRules(text);
  if (!parsed.ok) {
    return refusal(
      'invalid-rules',
      `The ${REPO_RULES_FILE} of ${describeRepo(repo)} is invalid. Fix it on the default branch (${defaultBranch}), then try again.`,
      { repo, file: REPO_RULES_FILE, errors: parsed.errors, defaultRules: DEFAULT_REPO_RULES_YAML },
    );
  }
  return { ok: true, repo, rules: parsed.rules };
}

function rulesStatus(read: ReadRulesResult): RulesStatus {
  if (read.ok) {
    return { status: 'ok', rules: read.rules };
  }
  switch (read.code) {
    case 'missing-rules':
      return { status: 'missing-rules' };
    case 'invalid-rules':
      return { status: 'invalid-rules', errors: read.details.errors };
    case 'repo-not-found':
      return { status: 'unreachable', message: read.message };
  }
}

function refusal<const Code extends string, const Details>(
  code: Code,
  message: string,
  details: Details,
): Refusal<Code, Details> {
  return { ok: false, code, message, details };
}

function normalizeHost(host: string): string {
  return host.trim().toLowerCase();
}

function normalizePath(path: string): string {
  return path.trim().replace(/^\/+|\/+$/g, '');
}

/** Forges compare hosts and repository paths case-insensitively. */
function repoKey(repo: RepoRef): string {
  return `${repo.forge}:${normalizeHost(repo.host)}/${normalizePath(repo.path).toLowerCase()}`;
}

function sameRepo(a: RepoRef, b: RepoRef): boolean {
  return repoKey(a) === repoKey(b);
}

function describeRepo(repo: RepoRef): string {
  return `${repo.host}/${repo.path}`;
}

function forgeName(forge: ForgeKind): string {
  return forge === 'github' ? 'GitHub' : 'GitLab';
}
