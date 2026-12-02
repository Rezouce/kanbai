/**
 * Pull/merge requests waiting for the user's approval, across every followed repository. See
 * `docs/architecture.md`, "Reviews".
 */
import type { UserConfigStore } from '../config/user-config.js';
import type { RepoRef } from '../domain/types.js';
import type { ForgeOpenChangeRequest } from '../forge/forge-client.js';
import { ForgeNotFoundError } from '../forge/errors.js';
import type { ForgeProvider } from './repositories.js';
import type { RepoWarning } from './tasks-read.js';

/** A pull request (GitHub) or merge request (GitLab) the user has not approved. */
export interface PendingReview {
  /**
   * Reference of the request: `acme/api#12` for a GitHub pull request, `group/web!12` for a
   * GitLab merge request, prefixed with `<host>/` when two followed repositories share the path.
   */
  readonly ref: string;
  readonly repo: RepoRef;
  /** Pull request number or merge request `iid`. */
  readonly number: number;
  readonly title: string;
  /** Web page of the request, on the forge. */
  readonly url: string;
  /** Login of the author. */
  readonly author: string;
  readonly createdAt: string;
  readonly updatedAt: string;
  /** Logins of the users whose approval counts now, sorted. */
  readonly approvedBy: readonly string[];
  /**
   * The forge says the request has the approvals it needs to be merged (GitHub review decision
   * `APPROVED`, GitLab `approved`).
   */
  readonly approved: boolean;
}

export interface PendingReviewFilters {
  /** Leave out the requests that already have the approvals they need to be merged. */
  readonly hideApproved?: boolean;
}

export interface PendingReviews {
  /** Oldest first. */
  readonly items: readonly PendingReview[];
  /** Repositories that could not be read, never thrown. */
  readonly warnings: readonly RepoWarning[];
}

export interface ReviewService {
  /**
   * The open pull/merge requests of every followed repository that are not drafts, not authored
   * by the user, and not approved by the user, oldest first. A repository that cannot be read is
   * reported in `warnings`.
   */
  listPendingReviews(filters?: PendingReviewFilters): Promise<PendingReviews>;
}

export interface ReviewServiceOptions {
  readonly config: UserConfigStore;
  readonly forgeProvider: ForgeProvider;
}

const sameLogin = (a: string, b: string): boolean => a.toLowerCase() === b.toLowerCase();

/** Creates the review service. Every call reads the forges again: nothing is cached. */
export function createReviewService(options: ReviewServiceOptions): ReviewService {
  const { config, forgeProvider } = options;

  return {
    async listPendingReviews(filters = {}) {
      const { repos } = await config.read();
      const refOf = refFormatter(repos);
      // One current user per host, read once per call.
      const users = new Map<string, Promise<string>>();
      const userOf = (repo: RepoRef): Promise<string> => {
        const key = `${repo.forge}:${repo.host.toLowerCase()}`;
        let login = users.get(key);
        if (login === undefined) {
          login = forgeProvider(repo.forge, repo.host)
            .getCurrentUser()
            .then((user) => user.login);
          users.set(key, login);
        }
        return login;
      };

      const results = await Promise.all(
        repos.map(async (repo) => {
          try {
            const client = forgeProvider(repo.forge, repo.host);
            const [me, requests] = await Promise.all([
              userOf(repo),
              client.listOpenChangeRequests(repo.path),
            ]);
            const items = requests
              .filter((request) => isPending(request, me))
              .map((request) => pendingReview(repo, request, refOf));
            return { items, warnings: [] };
          } catch (error) {
            return { items: [], warnings: [readWarning(repo, error)] };
          }
        }),
      );
      return {
        items: results
          .flatMap((result) => result.items)
          .filter((item) => filters.hideApproved !== true || !item.approved)
          .sort(
            (a, b) =>
              Date.parse(a.createdAt) - Date.parse(b.createdAt) || a.ref.localeCompare(b.ref),
          ),
        warnings: results.flatMap((result) => result.warnings),
      };
    },
  };
}

/** Not a draft, not authored by `me`, not approved by `me`. */
function isPending(request: ForgeOpenChangeRequest, me: string): boolean {
  return (
    !request.draft &&
    !sameLogin(request.author, me) &&
    !request.approvedBy.some((login) => sameLogin(login, me))
  );
}

function pendingReview(
  repo: RepoRef,
  request: ForgeOpenChangeRequest,
  refOf: (repo: RepoRef, number: number) => string,
): PendingReview {
  return {
    ref: refOf(repo, request.number),
    repo,
    number: request.number,
    title: request.title,
    url: request.url,
    author: request.author,
    createdAt: request.createdAt,
    updatedAt: request.updatedAt,
    approvedBy: request.approvedBy,
    approved: request.approved,
  };
}

/** `#` for a pull request, `!` for a merge request; the host only when paths collide. */
function refFormatter(repos: readonly RepoRef[]): (repo: RepoRef, number: number) => string {
  const counts = new Map<string, number>();
  for (const repo of repos) {
    const path = repo.path.toLowerCase();
    counts.set(path, (counts.get(path) ?? 0) + 1);
  }
  return (repo, number) => {
    const sign = repo.forge === 'gitlab' ? '!' : '#';
    const where =
      (counts.get(repo.path.toLowerCase()) ?? 0) > 1 ? `${repo.host}/${repo.path}` : repo.path;
    return `${where}${sign}${String(number)}`;
  };
}

function readWarning(repo: RepoRef, error: unknown): RepoWarning {
  const where = `${repo.host}/${repo.path}`;
  if (error instanceof ForgeNotFoundError) {
    return { repo, code: 'repo-not-found', message: `${where} was not found on ${repo.host}.` };
  }
  const reason = error instanceof Error ? error.message : String(error);
  return { repo, code: 'unreachable', message: `${where} could not be read: ${reason}` };
}
