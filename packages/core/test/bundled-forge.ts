import { ForgeNotFoundError } from '../src/forge/errors.js';
import type {
  ForgeClient,
  ForgeMilestone,
  IssueWithComments,
  RepoBatchItem,
  TaskDetailBundle,
} from '../src/forge/forge-client.js';
import { parseSprintMilestoneTitle } from '../src/services/sprint-model.js';

export interface BundledForgeOptions {
  /** An error for the repository `path` in the bundle read `kind`: that repository fails alone. */
  readonly failing?: (kind: BundleKind, path: string) => Error | undefined;
  /** An error for the whole bundle read `kind`: every repository fails. */
  readonly failingAll?: (kind: BundleKind) => Error | undefined;
  /** Leaves the comments of every sprint board issue out (null): the caller reads them. */
  readonly withoutSprintComments?: boolean;
  /**
   * Open milestones whose issues the sprint board bundle leaves out, as the adapters do past their
   * open milestones or issues per page: the caller reads them with `listIssuesByMilestone`.
   */
  readonly leftOutSprints?: (title: string) => boolean;
  /** Without `readMultiRepoMilestoneIssues`, as the GitHub adapter. */
  readonly withoutMilestoneIssues?: boolean;
}

export type BundleKind =
  'task' | 'backlog' | 'sprintBoard' | 'milestoneIssues' | 'milestones' | 'rules';

/**
 * `forge` with the optional bundle reads of `ForgeClient`, made of its fine-grained methods, as
 * the GitHub and GitLab adapters make them of GraphQL queries. `calls` lists the bundle reads.
 */
export function withBundles(
  forge: ForgeClient,
  options: BundledForgeOptions = {},
): { client: ForgeClient; calls: BundleKind[] } {
  const calls: BundleKind[] = [];

  const batch = async <T>(
    kind: BundleKind,
    paths: readonly string[],
    read: (path: string) => Promise<T>,
  ): Promise<ReadonlyMap<string, RepoBatchItem<T>>> => {
    calls.push(kind);
    const whole = options.failingAll?.(kind);
    if (whole !== undefined) throw whole;
    const items = new Map<string, RepoBatchItem<T>>();
    await Promise.all(
      paths.map(async (path) => {
        const error = options.failing?.(kind, path);
        if (error !== undefined) {
          items.set(path, { ok: false, error });
          return;
        }
        try {
          items.set(path, { ok: true, value: await read(path) });
        } catch (failure) {
          items.set(path, { ok: false, error: failure });
        }
      }),
    );
    return items;
  };

  const rules = async (path: string, rulesFile: string) => ({
    repository: await forge.getRepository(path),
    file: await forge.readFile(path, rulesFile),
  });

  const issuesOf = async (path: string, title: string): Promise<IssueWithComments[]> => {
    const issues = await forge.listIssuesByMilestone(path, title);
    return Promise.all(
      issues.map(async (issue) => ({
        issue,
        comments:
          options.withoutSprintComments === true
            ? null
            : await forge.listComments(path, issue.number),
      })),
    );
  };

  const extra: Partial<ForgeClient> = {
    async readTaskBundle(path, number, { rulesFile, includeLabels }): Promise<TaskDetailBundle> {
      calls.push('task');
      const error = options.failingAll?.('task') ?? options.failing?.('task', path);
      if (error !== undefined) throw error;
      const base = {
        ...(await rules(path, rulesFile)),
        ...(includeLabels ? { labels: await forge.listLabels(path) } : {}),
        milestones: await forge.listMilestones(path),
      };
      const issue = await forge.getIssue(path, number).catch((failure: unknown) => {
        if (failure instanceof ForgeNotFoundError) return null;
        throw failure;
      });
      if (issue === null) {
        return {
          ...base,
          issue,
          comments: [],
          labelEvents: [],
          stateEvents: [],
          linkedChangeRequests: [],
        };
      }
      return {
        ...base,
        issue,
        comments: await forge.listComments(path, number),
        labelEvents: await forge.listLabelEvents(path, number),
        stateEvents: await forge.listStateEvents(path, number),
        linkedChangeRequests: await forge.getLinkedChangeRequests(path, number),
      };
    },

    readMultiRepoBacklog(paths, { rulesFile, includeLabels, includeMilestones }) {
      return batch('backlog', paths, async (path) => ({
        ...(await rules(path, rulesFile)),
        ...(includeLabels ? { labels: await forge.listLabels(path) } : {}),
        ...(includeMilestones ? { milestones: await forge.listMilestones(path) } : {}),
        openIssues: await forge.listOpenIssues(path),
      }));
    },

    readMultiRepoSprintBoard(paths, { rulesFile, includeLabels, team }) {
      return batch('sprintBoard', paths, async (path) => {
        const milestones = await forge.listMilestones(path);
        // The open sprints of the team, as the adapters read them.
        const open = milestones.filter(
          (milestone) =>
            milestone.state === 'open' &&
            parseSprintMilestoneTitle(milestone.title, team) !== null &&
            options.leftOutSprints?.(milestone.title) !== true,
        );
        const milestoneIssues = Object.fromEntries(
          await Promise.all(
            open.map(
              async (milestone) =>
                [milestone.title, await issuesOf(path, milestone.title)] as const,
            ),
          ),
        );
        return {
          ...(await rules(path, rulesFile)),
          ...(includeLabels ? { labels: await forge.listLabels(path) } : {}),
          milestones,
          milestoneIssues,
        };
      });
    },

    ...(options.withoutMilestoneIssues === true
      ? {}
      : {
          readMultiRepoMilestoneIssues(paths: readonly string[], title: string) {
            return batch('milestoneIssues', paths, (path) =>
              options.leftOutSprints?.(title) === true
                ? Promise.resolve(null)
                : issuesOf(path, title),
            );
          },
        }),

    listMultiRepoMilestones(paths) {
      return batch('milestones', paths, (path): Promise<readonly ForgeMilestone[]> =>
        forge.listMilestones(path),
      );
    },

    readMultiRepoRules(paths, rulesFile) {
      return batch('rules', paths, (path) => rules(path, rulesFile));
    },
  };

  const client = new Proxy(forge, {
    get(target, property, receiver) {
      if (typeof property === 'string' && property in extra) {
        return extra[property as keyof ForgeClient];
      }
      const value: unknown = Reflect.get(target, property, receiver);
      return typeof value === 'function' ? (value.bind(target) as unknown) : value;
    },
  });
  return { client, calls };
}
