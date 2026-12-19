import { rulesTeams } from '../config/repo-rules.js';
import type { UserConfigStore } from '../config/user-config.js';
import { parseSprintName } from '../domain/sprint-records.js';
import type { RepoRef } from '../domain/types.js';
import type { ForgeMilestone } from '../forge/forge-client.js';
import { describeRepo, errorMessage, type RepoWarning } from './common.js';
import type { RepositoryService } from './repositories.js';

/** A team found in the sprint milestones of repositories that declare no `teams`. */
export interface SprintTeam {
  readonly team: string;
  /** The repositories with a `Sprint <N> · <team>` milestone, in configuration order. */
  readonly repos: readonly RepoRef[];
}

export interface SprintTeamsResult {
  /** By team key. */
  readonly teams: readonly SprintTeam[];
  /** Repositories whose rules or milestones could not be read (`unreachable`). */
  readonly warnings: readonly RepoWarning[];
}

export interface SprintTeams {
  /**
   * The teams of the sprints of the followed repositories that declare no `teams` in
   * `.kanbai.yaml`: a team runs its sprints there under its name (`Sprint 4 · api`), open or
   * closed, so the user can pick it although no rules file lists it. Repositories whose rules
   * are refused are left out; those whose rules or milestones cannot be read (a forge error)
   * are warnings.
   */
  sprintTeams(): Promise<SprintTeamsResult>;
}

export interface SprintTeamsOptions {
  readonly config: UserConfigStore;
  readonly repositories: Pick<RepositoryService, 'getRules'>;
  /** Milestones of a repository, cached like the other sprint reads. */
  readonly listMilestones: (repo: RepoRef) => Promise<readonly ForgeMilestone[]>;
}

export function createSprintTeams(options: SprintTeamsOptions): SprintTeams {
  const { config, repositories, listMilestones } = options;
  return {
    async sprintTeams() {
      const { repos } = await config.read();
      const reads = await Promise.all(
        repos.map(async (repo) => {
          try {
            const rules = await repositories.getRules(repo);
            if (!rules.ok || rulesTeams(rules.rules) !== null) return null;
            return { repo, milestones: await listMilestones(repo), error: null };
          } catch (error) {
            return { repo, milestones: null, error };
          }
        }),
      );
      const byTeam = new Map<string, RepoRef[]>();
      const warnings: RepoWarning[] = [];
      for (const read of reads) {
        if (read === null) continue;
        if (read.milestones === null) {
          warnings.push({
            repo: read.repo,
            code: 'unreachable',
            message: `The sprints of ${describeRepo(read.repo)} could not be read: ${errorMessage(read.error)}`,
          });
          continue;
        }
        const teams = new Set<string>();
        for (const milestone of read.milestones) {
          const team = parseSprintName(milestone.title)?.team ?? null;
          if (team !== null) teams.add(team);
        }
        for (const team of teams) byTeam.set(team, [...(byTeam.get(team) ?? []), read.repo]);
      }
      return {
        teams: [...byTeam]
          .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
          .map(([team, list]) => ({ team, repos: list })),
        warnings,
      };
    },
  };
}
