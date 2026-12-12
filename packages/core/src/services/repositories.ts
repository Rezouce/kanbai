import {
  DEFAULT_REPO_RULES_YAML,
  TEAM_KEY_PATTERN,
  parseRepoRules,
  type RepoRules,
} from '../config/repo-rules.js';
import {
  repoName,
  repoNameKey,
  userTeam,
  type UserConfig,
  type UserConfigStore,
} from '../config/user-config.js';
import { invalidHostMessage, isForgeHost, redactHost } from '../domain/host.js';
import type { ForgeKind, RepoRef } from '../domain/types.js';
import { ForgeNotFoundError } from '../forge/errors.js';
import type { ForgeClient, ForgeLabel, ForgeRepository } from '../forge/forge-client.js';
import {
  describeRepo,
  errorMessage,
  ignoreRejection,
  refusal,
  repoKey,
  sameRepo,
  type Refusal,
} from './common.js';
import { provisionLabels as provisionRepoLabels, type ProvisionLabelsResult } from './labels.js';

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
 * Creates the KanbAI labels in a repository that was just followed, or whose rules changed
 * (label provisioning). Must be idempotent: following a repository again runs it again.
 */
export type LabelProvisioner = (
  client: ForgeClient,
  repo: RepoRef,
  rules: RepoRules,
  /** The labels of the repository, when they are already being read. */
  labels?: Promise<readonly ForgeLabel[]>,
) => Promise<ProvisionLabelsResult>;

/** Labels read ahead of provisioning, and how many provisionings had started when they were. */
interface LabelsRead {
  readonly labels: Promise<readonly ForgeLabel[]>;
  readonly afterRuns: number;
}

/** The label provisioning of `@kanbai/core`, `provisionLabels`. */
export const defaultLabelProvisioner: LabelProvisioner = (client, repo, rules, labels) =>
  provisionRepoLabels(client, repo.path, rules, labels);

/**
 * The host is not a plain host name with an optional port: it carries user info, a path or other
 * characters. `details.host` has any user info replaced with `***`.
 */
export type InvalidHostRefusal = Refusal<'invalid-host', { readonly host: string }>;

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
      /** What label provisioning created, and the labels to warn about. */
      readonly labels: ProvisionLabelsResult;
    }
  | InvalidHostRefusal
  | ForgeRequiredRefusal
  | ForgeMismatchRefusal
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

export type UnfollowResult = { readonly ok: true; readonly repo: RepoRef } | NotFollowedRefusal;

export type RenameResult =
  { readonly ok: true; readonly repo: RepoRef; readonly name: string | null } | NotFollowedRefusal;

/** The team key is not lowercase kebab-case. */
export type InvalidTeamRefusal = Refusal<'invalid-team', { readonly team: string }>;

export type SetUserTeamResult =
  { readonly ok: true; readonly team: string | null } | InvalidTeamRefusal;

export type GetRulesResult =
  | {
      readonly ok: true;
      readonly rules: RepoRules;
      /**
       * Present when reading the rules ran label provisioning: the first read of a repository
       * by this service, or a read after `refresh()` that found other types.
       */
      readonly labels?: ProvisionLabelsResult;
      /** Present when that label provisioning failed: the error message, to show as a warning. */
      readonly labelProvisioningError?: string;
    }
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

/** State of the rules of a followed repository, as `list` read them. */
export type RulesStatus =
  | { readonly status: 'ok'; readonly rules: RepoRules }
  /**
   * No `.kanbai.yaml`: `defaultRules` (`DEFAULT_REPO_RULES_YAML`) is the file to commit at the
   * root of `defaultBranch`.
   */
  | {
      readonly status: 'missing-rules';
      readonly file: typeof REPO_RULES_FILE;
      readonly defaultBranch: string;
      readonly defaultRules: string;
    }
  | { readonly status: 'invalid-rules'; readonly errors: readonly string[] }
  /** The repository or its rules could not be read: not found, authentication, network. */
  | { readonly status: 'unreachable'; readonly message: string };

export interface FollowedRepository {
  readonly repo: RepoRef;
  /** Display name from the configuration, null when it has none: show `host/path` then. */
  readonly name: string | null;
  readonly rules: RulesStatus;
}

export interface RepositoryServiceOptions {
  readonly config: UserConfigStore;
  readonly forgeProvider: ForgeProvider;
  /** Default `defaultLabelProvisioner`. */
  readonly provisionLabels?: LabelProvisioner;
}

/**
 * Followed repositories and their rules. Forge errors other than "not found" (authentication,
 * rate limit, network) are thrown as `ForgeError`; business refusals are returned.
 */
export interface RepositoryService {
  /**
   * Follows a repository. Refuses when the host is not a plain host name, the forge kind is unknown, the repository is not found,
   * or its `.kanbai.yaml` is missing or invalid. On success, saves the configuration (unless the
   * repository was already followed), then runs label provisioning.
   */
  follow(request: FollowRequest): Promise<FollowResult>;
  /** Removes a repository from the followed list. */
  unfollow(repo: RepoRef): Promise<UnfollowResult>;
  /** Saves the display name of a followed repository; a blank name or null removes it. */
  rename(repo: RepoRef, name: string | null): Promise<RenameResult>;
  /** Team of the user from the configuration, null when they have none. */
  getUserTeam(): Promise<string | null>;
  /**
   * Saves the team of the user (a team key of the `teams` of `.kanbai.yaml`); null removes it.
   * The key is not checked against the followed repositories: the backlog warns when a
   * repository with teams does not declare it.
   */
  setUserTeam(team: string | null): Promise<SetUserTeamResult>;
  /** Every followed repository, in configuration order, with its rules read again from the forge. */
  list(): Promise<FollowedRepository[]>;
  /**
   * Every followed repository, in configuration order, reusing cached valid rules when present
   * and reading uncached ones from the forge. Used by task screens (Backlog, Kanban, Task detail)
   * so switching screens does not re-read `.kanbai.yaml` on every mount.
   */
  listCached(): Promise<FollowedRepository[]>;
  /**
   * Rules of a repository, cached in memory until `refresh()`. Refusals are not cached. When the
   * rules are read from the forge and their types differ from the ones labels were last
   * provisioned for (or labels were never provisioned by this service), label provisioning runs
   * again, so that a type added to `.kanbai.yaml` gets its label.
   */
  getRules(repo: RepoRef): Promise<GetRulesResult>;
  /**
   * Whether the last `getRules` of `repo` was refused or failed, until a `getRules` succeeds or
   * `refresh()`: reads made ahead of its rules would be lost.
   */
  rulesRefused(repo: RepoRef): boolean;
  /**
   * Whether `repo` still needs label provisioning checked on its next `getRules` read (not yet
   * provisioned in this process, no provisioning running, and rules not refused).
   */
  needsLabelProvisioning?(repo: RepoRef): boolean;
  /**
   * Registers an in-flight bundle read of `repo`'s metadata, `.kanbai.yaml` content and optional
   * labels so concurrent `getRules` and `listCached` calls share it instead of making separate
   * `getRepository`, `readFile` and `listLabels` requests.
   */
  registerRead?(
    repo: RepoRef,
    read: Promise<{
      readonly repository: ForgeRepository;
      readonly file: string | null;
      readonly labels?: readonly ForgeLabel[];
    }>,
    includeLabels?: boolean,
  ): void;
  /** Clears the rules cache: the next `getRules` reads the rules again. */
  refresh(): void;
}

export function createRepositoryService(options: RepositoryServiceOptions): RepositoryService {
  const { config, forgeProvider } = options;
  const provisionLabels = options.provisionLabels ?? defaultLabelProvisioner;
  const rulesCache = new Map<string, RepoRules>();
  // Type keys labels were last provisioned for, by repository. Kept across `refresh()`.
  const provisionedTypes = new Map<string, string>();
  // Provisioning running for a repository. Concurrent calls share it instead of racing to create
  // the same labels; a call for other types waits for it, then runs.
  const running = new Map<string, { types: string; result: Promise<ProvisionLabelsResult> }>();
  // Rules reads running, by repository: concurrent `list` and `getRules` calls share one read.
  const reading = new Map<string, Promise<ReadRulesResult>>();
  // Labels read at the same time as the rules of a repository not provisioned yet, by repository:
  // concurrent `getRules` calls share one read.
  const labelReads = new Map<string, LabelsRead>();
  // Provisionings started, by repository: labels read before the last one may miss what it created.
  const provisionRuns = new Map<string, number>();
  // Repositories whose last rules read was refused (no repository, no valid rules) or failed, until
  // a rules read succeeds or `refresh()`: their labels are not read ahead (`rulesRefused`).
  const withoutRules = new Set<string>();
  // Rule types whose label provisioning `getRules` already ran since the last `refresh()`, failed
  // or not, by repository as it was asked for: cached rules read by `list` are provisioned once.
  const provisionTried = new Map<string, string>();
  // Incremented by `refresh()`: a read started before it must not fill the cache when it ends.
  let generation = 0;

  const readRules = (client: ForgeClient, repo: RepoRef): Promise<ReadRulesResult> => {
    const key = repoKey(repo);
    const current = reading.get(key);
    if (current !== undefined) return current;
    const read = readRepoRules(client, repo).finally(() => {
      if (reading.get(key) === read) reading.delete(key);
    });
    reading.set(key, read);
    return read;
  };

  /**
   * Primes `reading` with a single host-level batched GraphQL query (`readMultiRepoRules`) for
   * repositories on the same host that are not already being read (and, when `skipCached`, not
   * already in `rulesCache`).
   */
  const primeBatchRules = (repos: readonly RepoRef[], skipCached: boolean): void => {
    const byHost = new Map<string, RepoRef[]>();
    for (const repo of repos) {
      const key = repoKey(repo);
      if (reading.has(key)) continue;
      if (skipCached && rulesCache.has(key)) continue;
      const hostKey = `${repo.forge}:${repo.host.toLowerCase()}`;
      const list = byHost.get(hostKey) ?? [];
      list.push(repo);
      byHost.set(hostKey, list);
    }
    for (const hostRepos of byHost.values()) {
      const first = hostRepos[0];
      if (first === undefined || hostRepos.length <= 1) continue;
      const client = forgeProvider(first.forge, first.host);
      if (client.readMultiRepoRules === undefined) continue;
      const batchPromise = client.readMultiRepoRules(
        hostRepos.map((repo) => repo.path),
        REPO_RULES_FILE,
      );
      ignoreRejection(batchPromise);
      for (const repo of hostRepos) {
        const key = repoKey(repo);
        const read: Promise<ReadRulesResult> = batchPromise
          .then((map) => {
            const entry = map.get(repo.path) ?? map.get(repo.path.toLowerCase());
            if (entry === undefined) {
              return refusal(
                'repo-not-found',
                `${describeRepo(repo)} does not exist, or your ${forgeName(repo.forge)} account cannot see it.`,
                { repo },
              );
            }
            if (!entry.ok) {
              if (entry.error instanceof ForgeNotFoundError) {
                return refusal(
                  'repo-not-found',
                  `${describeRepo(repo)} does not exist, or your ${forgeName(repo.forge)} account cannot see it.`,
                  { repo },
                );
              }
              throw entry.error;
            }
            return parseRulesFromRead(
              { ...repo, path: entry.value.repository.path },
              entry.value.repository.defaultBranch,
              entry.value.file,
            );
          })
          .finally(() => {
            if (reading.get(key) === read) reading.delete(key);
          });
        ignoreRejection(read);
        reading.set(key, read);
      }
    }
  };

  /**
   * The labels of a repository whose labels were never provisioned and are not being provisioned,
   * read at the same time as its rules so that provisioning does not wait for them after the rules.
   * Undefined otherwise, and for a repository whose last rules read found no valid rules.
   */
  const prefetchLabels = (client: ForgeClient, repo: RepoRef): LabelsRead | undefined => {
    const key = repoKey(repo);
    if (provisionedTypes.has(key) || running.has(key) || withoutRules.has(key)) return undefined;
    let read = labelReads.get(key);
    if (read === undefined) {
      read = { labels: client.listLabels(repo.path), afterRuns: provisionRuns.get(key) ?? 0 };
      // Unused when the rules cannot be read: its failure is then nobody's.
      ignoreRejection(read.labels);
      labelReads.set(key, read);
    }
    return read;
  };

  const provision = (
    client: ForgeClient,
    repo: RepoRef,
    rules: RepoRules,
    prefetched?: LabelsRead,
  ): Promise<ProvisionLabelsResult> => {
    const key = repoKey(repo);
    const types = typesKey(rules);
    const current = running.get(key);
    if (current?.types === types) {
      return current.result;
    }
    const previous = current?.result.catch(() => undefined) ?? Promise.resolve(undefined);
    const result = previous
      .then(() => {
        const runs = provisionRuns.get(key) ?? 0;
        provisionRuns.set(key, runs + 1);
        // Labels read before another provisioning started may miss what it created.
        return prefetched?.afterRuns === runs
          ? provisionLabels(client, repo, rules, prefetched.labels)
          : provisionLabels(client, repo, rules);
      })
      .then((provisioned) => {
        provisionedTypes.set(key, types);
        return provisioned;
      })
      .finally(() => {
        if (running.get(key)?.result === result) {
          running.delete(key);
        }
      });
    running.set(key, { types, result });
    return result;
  };

  /** Valid rules, with the labels they need provisioned, or why provisioning failed. */
  const withLabels = async (
    client: ForgeClient,
    repo: RepoRef,
    rules: RepoRules,
    prefetched?: LabelsRead,
  ): Promise<GetRulesResult> => {
    try {
      const provisioned = await provision(client, repo, rules, prefetched);
      return { ok: true, rules, labels: provisioned };
    } catch (error) {
      // The rules are valid: a failed label write must not keep every command from reading
      // them. Provisioning runs again on the first read after the next `refresh()`.
      return { ok: true, rules, labelProvisioningError: errorMessage(error) };
    }
  };

  return {
    async follow(request) {
      const host = normalizeHost(request.host);
      const path = normalizePath(request.path);
      if (!isForgeHost(host)) {
        return refusal('invalid-host', invalidHostMessage(host), { host: redactHost(host) });
      }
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

      const requested: RepoRef = { forge, host, path };
      const { followedAsIs, followedRenamed } = await updateConfig(config, (current) => {
        const asIs = current.repos.some((followed) => sameRepo(followed, repo));
        // The forge redirects a renamed repository: replace the entry saved under the former path.
        const renamed = !asIs && current.repos.some((followed) => sameRepo(followed, requested));
        const flags = { followedAsIs: asIs, followedRenamed: renamed };
        if (renamed) {
          // The display name follows the repository to its new path.
          const name = repoName(current, requested);
          const names = withoutName(current.names, requested);
          return {
            write: {
              ...current,
              repos: current.repos.map((followed) =>
                sameRepo(followed, requested) ? repo : followed,
              ),
              names: name === null ? names : { ...names, [repoNameKey(repo)]: name },
            },
            result: flags,
          };
        }
        if (!asIs) {
          return { write: { ...current, repos: [...current.repos, repo] }, result: flags };
        }
        return { result: flags };
      });
      if (followedRenamed) {
        rulesCache.delete(repoKey(requested));
      }
      const alreadyFollowed = followedAsIs || followedRenamed;
      rulesCache.set(repoKey(repo), rules);
      const labels = await provision(client, repo, rules);
      return { ok: true, repo, rules, alreadyFollowed, labels };
    },

    async unfollow(repo) {
      const followed = await updateConfig(config, (current) => {
        const found = current.repos.find((candidate) => sameRepo(candidate, repo));
        if (found === undefined) return { result: undefined };
        return {
          write: {
            ...current,
            repos: current.repos.filter((candidate) => !sameRepo(candidate, repo)),
            names: withoutName(current.names, found),
          },
          result: found,
        };
      });
      if (followed === undefined) {
        return refusal('not-followed', `${describeRepo(repo)} is not followed.`, { repo });
      }
      rulesCache.delete(repoKey(followed));
      provisionedTypes.delete(repoKey(followed));
      return { ok: true, repo: followed };
    },

    async rename(repo, name) {
      const trimmed = name === null ? '' : name.trim();
      const followed = await updateConfig(config, (current) => {
        const found = current.repos.find((candidate) => sameRepo(candidate, repo));
        if (found === undefined) return { result: undefined };
        const names = withoutName(current.names, found);
        return {
          write: {
            ...current,
            names: trimmed === '' ? names : { ...names, [repoNameKey(found)]: trimmed },
          },
          result: found,
        };
      });
      if (followed === undefined) {
        return refusal('not-followed', `${describeRepo(repo)} is not followed.`, { repo });
      }
      return { ok: true, repo: followed, name: trimmed === '' ? null : trimmed };
    },

    async getUserTeam() {
      return userTeam(await config.read());
    },

    async setUserTeam(team) {
      const key = team?.trim() ?? '';
      if (key !== '' && !TEAM_KEY_PATTERN.test(key)) {
        return refusal(
          'invalid-team',
          `Invalid team key "${key}": expected lowercase kebab-case (a-z, 0-9 and single hyphens).`,
          { team: key },
        );
      }
      await updateConfig(config, (current) => {
        // Every other field is kept, including those a later version of `UserConfig` adds.
        const next: { -readonly [Field in keyof UserConfig]: UserConfig[Field] } = { ...current };
        if (key === '') {
          delete next.team;
        } else {
          next.team = key;
        }
        return { write: next, result: undefined };
      });
      return { ok: true, team: key === '' ? null : key };
    },

    async list() {
      const current = await config.read();
      const started = generation;
      primeBatchRules(current.repos, false);
      return Promise.all(
        current.repos.map(async (repo): Promise<FollowedRepository> => {
          const name = repoName(current, repo);
          try {
            const read = await readRules(forgeProvider(repo.forge, repo.host), repo);
            if (read.ok) {
              withoutRules.delete(repoKey(repo));
              if (started === generation) {
                rulesCache.set(repoKey(repo), read.rules);
              }
            } else {
              withoutRules.add(repoKey(repo));
              if (started === generation) rulesCache.delete(repoKey(repo));
            }
            return { repo, name, rules: rulesStatus(read) };
          } catch (error) {
            withoutRules.add(repoKey(repo));
            if (started === generation) rulesCache.delete(repoKey(repo));
            return {
              repo,
              name,
              rules: {
                status: 'unreachable',
                message: errorMessage(error),
              },
            };
          }
        }),
      );
    },

    async listCached() {
      const current = await config.read();
      const started = generation;
      primeBatchRules(current.repos, true);
      return Promise.all(
        current.repos.map(async (repo): Promise<FollowedRepository> => {
          const name = repoName(current, repo);
          const cached = rulesCache.get(repoKey(repo));
          if (cached !== undefined) {
            return { repo, name, rules: { status: 'ok', rules: cached } };
          }
          try {
            const read = await readRules(forgeProvider(repo.forge, repo.host), repo);
            if (read.ok) {
              withoutRules.delete(repoKey(repo));
              if (started === generation) {
                rulesCache.set(repoKey(repo), read.rules);
              }
            } else {
              withoutRules.add(repoKey(repo));
            }
            return { repo, name, rules: rulesStatus(read) };
          } catch (error) {
            withoutRules.add(repoKey(repo));
            return {
              repo,
              name,
              rules: {
                status: 'unreachable',
                message: errorMessage(error),
              },
            };
          }
        }),
      );
    },

    async getRules(repo) {
      const cached = rulesCache.get(repoKey(repo));
      if (cached !== undefined) {
        // `list` and `listCached` fill the cache without provisioning: the first `getRules` after
        // them still creates the missing labels.
        const types = typesKey(cached);
        if (
          provisionedTypes.get(repoKey(repo)) === types ||
          provisionTried.get(repoKey(repo)) === types
        ) {
          return { ok: true, rules: cached };
        }
        provisionTried.set(repoKey(repo), types);
        return withLabels(forgeProvider(repo.forge, repo.host), repo, cached);
      }
      const client = forgeProvider(repo.forge, repo.host);
      const started = generation;
      const labels = prefetchLabels(client, repo);
      const read = await readRules(client, repo)
        .catch((error: unknown) => {
          withoutRules.add(repoKey(repo));
          throw error;
        })
        .finally(() => labelReads.delete(repoKey(repo)));
      if (!read.ok) {
        withoutRules.add(repoKey(repo));
        return read;
      }
      withoutRules.delete(repoKey(repo));
      // A read that predates the last refresh may hold rules older than the cached ones.
      if (started === generation) {
        rulesCache.set(repoKey(repo), read.rules);
      }
      if (provisionedTypes.get(repoKey(read.repo)) === typesKey(read.rules)) {
        return { ok: true, rules: read.rules };
      }
      provisionTried.set(repoKey(repo), typesKey(read.rules));
      return withLabels(client, read.repo, read.rules, labels);
    },

    rulesRefused(repo) {
      return withoutRules.has(repoKey(repo));
    },

    needsLabelProvisioning(repo) {
      const key = repoKey(repo);
      return !provisionedTypes.has(key) && !running.has(key) && !withoutRules.has(key);
    },

    registerRead(repo, source, includeLabels = false) {
      const key = repoKey(repo);
      if (!rulesCache.has(key) && !reading.has(key)) {
        const read: Promise<ReadRulesResult> = source
          .then(({ repository, file }) =>
            parseRulesFromRead({ ...repo, path: repository.path }, repository.defaultBranch, file),
          )
          .catch((error: unknown) => {
            if (error instanceof ForgeNotFoundError) {
              return refusal(
                'repo-not-found',
                `${describeRepo(repo)} does not exist, or your ${forgeName(repo.forge)} account cannot see it.`,
                { repo },
              );
            }
            throw error;
          })
          .finally(() => {
            if (reading.get(key) === read) reading.delete(key);
          });
        ignoreRejection(read);
        reading.set(key, read);
      }

      if (
        includeLabels &&
        !provisionedTypes.has(key) &&
        !running.has(key) &&
        !withoutRules.has(key) &&
        !labelReads.has(key)
      ) {
        const labelsPromise = source.then((bundle) => {
          if (bundle.labels !== undefined) return bundle.labels;
          return forgeProvider(repo.forge, repo.host).listLabels(repo.path);
        });
        ignoreRejection(labelsPromise);
        labelReads.set(key, { labels: labelsPromise, afterRuns: provisionRuns.get(key) ?? 0 });
      }
    },

    refresh() {
      generation += 1;
      rulesCache.clear();
      provisionTried.clear();
      withoutRules.clear();
      // A read started before the refresh may predate a change on the forge: later reads start anew.
      reading.clear();
    },
  };
}

/** What an `updateConfig` step returns: the configuration to write, if any, and its result. */
interface ConfigUpdate<T> {
  readonly write?: UserConfig;
  readonly result: T;
}

// Configuration updates running, by store: every read-modify-write of a store waits for the
// previous one, so that concurrent updates of one process (two requests to the server) do not
// overwrite each other. Shared by every service built on the same store. Across processes (CLI
// commands, the local server), the store's `exclusive` serializes them.
const configUpdates = new WeakMap<UserConfigStore, Promise<unknown>>();

/**
 * Reads the configuration, applies `update` and writes what it returns, after every update of the
 * same store started before it has settled, inside the store's `exclusive` when it has one.
 */
function updateConfig<T>(
  store: UserConfigStore,
  update: (current: UserConfig) => ConfigUpdate<T>,
): Promise<T> {
  const previous = configUpdates.get(store) ?? Promise.resolve();
  const next = previous
    .catch(() => undefined)
    .then(() => {
      const run = async (): Promise<T> => {
        const { write, result } = update(await store.read());
        if (write !== undefined) {
          await store.write(write);
        }
        return result;
      };
      return store.exclusive === undefined ? run() : store.exclusive(run);
    });
  configUpdates.set(store, next);
  void next
    .catch(() => undefined)
    .then(() => {
      if (configUpdates.get(store) === next) configUpdates.delete(store);
    });
  return next;
}

type ReadRulesResult =
  | { readonly ok: true; readonly repo: RepoRef; readonly rules: RepoRules }
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

/**
 * Reads the repository and its `.kanbai.yaml`, both at the same time; the file again at the path
 * the forge gave when it differs (a repository renamed on the forge). Forge errors other than
 * "not found" are thrown; the error of the repository read wins over the one of the file.
 */
async function readRepoRules(client: ForgeClient, requested: RepoRef): Promise<ReadRulesResult> {
  let defaultBranch: string;
  let repo: RepoRef;
  let text: string | null;
  try {
    const [found, file] = await Promise.allSettled([
      client.getRepository(requested.path),
      client.readFile(requested.path, REPO_RULES_FILE),
    ]);
    if (found.status === 'rejected') throw found.reason;
    repo = { ...requested, path: found.value.path };
    defaultBranch = found.value.defaultBranch;
    if (found.value.path !== requested.path) {
      text = await client.readFile(found.value.path, REPO_RULES_FILE);
    } else if (file.status === 'rejected') {
      throw file.reason;
    } else {
      text = file.value;
    }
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

  return parseRulesFromRead(repo, defaultBranch, text);
}

function parseRulesFromRead(
  repo: RepoRef,
  defaultBranch: string,
  text: string | null,
): ReadRulesResult {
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
    case 'missing-rules': {
      const { file, defaultBranch, defaultRules } = read.details;
      return { status: 'missing-rules', file, defaultBranch, defaultRules };
    }
    case 'invalid-rules':
      return { status: 'invalid-rules', errors: read.details.errors };
    case 'repo-not-found':
      return { status: 'unreachable', message: read.message };
  }
}

function normalizeHost(host: string): string {
  return host.trim().toLowerCase();
}

function normalizePath(path: string): string {
  return path.trim().replace(/^\/+|\/+$/g, '');
}

/** What label provisioning depends on: the type keys and the team keys. */
function typesKey(rules: RepoRules): string {
  return `${Object.keys(rules.types).sort().join(',')}|${[...(rules.teams ?? [])].sort().join(',')}`;
}

/** `names` without the display name of `repo`. */
function withoutName(
  names: Readonly<Record<string, string>> | undefined,
  repo: RepoRef,
): Record<string, string> {
  const key = repoNameKey(repo);
  return Object.fromEntries(Object.entries(names ?? {}).filter(([candidate]) => candidate !== key));
}

function forgeName(forge: ForgeKind): string {
  return forge === 'github' ? 'GitHub' : 'GitLab';
}
