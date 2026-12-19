import { rulesTeams } from '../config/repo-rules.js';
import { parseSprintName } from '../domain/sprint-records.js';
import type { RepoRef } from '../domain/types.js';
import { describeRepo, errorMessage, repoKey, sameRepo, type RepoWarning } from './common.js';
import type { RepositoryService } from './repositories.js';
import type { ClosingSprintsRead } from './sprint-model.js';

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
  readonly repositories: Pick<RepositoryService, 'getRules'>;
  /** The milestone read of the sprints (`readSprints({ cached: true })` of the sprint service). */
  readonly readSprints: () => Promise<
    Pick<ClosingSprintsRead, 'repos' | 'milestones' | 'repoWarnings'>
  >;
}

export function createSprintTeams(options: SprintTeamsOptions): SprintTeams {
  const { repositories, readSprints } = options;

  /** Whether the repository declares no `teams`; a forge error is a warning. */
  const withoutTeams = async (repo: RepoRef): Promise<boolean | RepoWarning> => {
    try {
      const rules = await repositories.getRules(repo);
      return rules.ok && rulesTeams(rules.rules) === null;
    } catch (error) {
      return {
        repo,
        code: 'unreachable',
        message: `The rules of ${describeRepo(repo)} could not be read: ${errorMessage(error)}`,
      };
    }
  };

  return {
    async sprintTeams() {
      const read = await readSprints();
      const kept = await Promise.all(read.repos.map(withoutTeams));
      const byTeam = new Map<string, RepoRef[]>();
      const warnings: RepoWarning[] = [];
      read.repos.forEach((repo, index) => {
        const verdict = kept[index];
        if (verdict === undefined || verdict === false) return;
        if (verdict !== true) {
          warnings.push(verdict);
          return;
        }
        const milestones = read.milestones.get(repoKey(repo));
        if (milestones === undefined) {
          warnings.push(...read.repoWarnings.filter((warning) => sameRepo(warning.repo, repo)));
          return;
        }
        const teams = new Set<string>();
        for (const milestone of milestones) {
          const team = parseSprintName(milestone.title)?.team ?? null;
          if (team !== null) teams.add(team);
        }
        for (const team of teams) byTeam.set(team, [...(byTeam.get(team) ?? []), repo]);
      });
      return {
        teams: [...byTeam]
          .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
          .map(([team, list]) => ({ team, repos: list })),
        warnings,
      };
    },
  };
}
