import { formatSp } from '../task/task.js';
import { repoKey, type RepoRef } from '../repositories/repositories.js';
import { plural } from './closing.js';
import type { SprintListBody } from './sprints.js';

export type SprintTrends = NonNullable<SprintListBody['trends']>;
export type SprintTrend = SprintTrends['sprints'][number];

export interface TrendPoint {
  readonly sprint: number;
  readonly name: string;
  /** Null when there is nothing to plot: the column shows `-`. */
  readonly value: number | null;
  readonly text: string;
  /** The value as part of its whole, for the pointer and screen readers. */
  readonly detail: string;
  readonly incomplete: boolean;
}

/** `21`, `+20` when `signed`, `-` for null: for a column whose title gives the unit. */
function percentValue(ratio: number | null, signed = false): string {
  if (ratio === null) return '-';
  const percent = Math.round(ratio * 100);
  return `${signed && percent > 0 ? '+' : ''}${String(percent)}`;
}

/** `21 %`, `+20 %` when `signed`, `-` for null. */
export function formatPercent(ratio: number | null, signed = false): string {
  return ratio === null ? '-' : `${percentValue(ratio, signed)} %`;
}

type Figures = NonNullable<SprintTrend['figures']>;

function points(
  sprints: readonly SprintTrend[],
  read: (figures: Figures) => Pick<TrendPoint, 'value' | 'text' | 'detail'>,
): TrendPoint[] {
  return sprints.map(({ sprint, name, figures }) => ({
    sprint,
    name,
    ...(figures === null
      ? { value: null, text: '-', detail: 'figures cannot be read' }
      : read(figures)),
    incomplete: figures?.incomplete ?? false,
  }));
}

export function velocityPoints(sprints: readonly SprintTrend[]): TrendPoint[] {
  return points(sprints, ({ doneSp }) => ({
    value: doneSp,
    text: formatSp(doneSp),
    detail: `${formatSp(doneSp)} SP done`,
  }));
}

export function notPlannedPoints(sprints: readonly SprintTrend[]): TrendPoint[] {
  return points(sprints, ({ notPlannedShare, notPlannedDoneSp, doneSp }) => ({
    value: notPlannedShare,
    text: percentValue(notPlannedShare),
    detail:
      notPlannedShare === null
        ? 'no story point done'
        : `${formatPercent(notPlannedShare)}, ${formatSp(notPlannedDoneSp)} of ${formatSp(doneSp)} SP done`,
  }));
}

export function estimateGapPoints(sprints: readonly SprintTrend[]): TrendPoint[] {
  return points(sprints, ({ estimateGap: { ratio, estimatedSp, revisedSp } }) => ({
    value: ratio,
    text: percentValue(ratio, true),
    detail:
      ratio === null
        ? 'no estimated task to compare'
        : `${formatPercent(ratio, true)}, ${formatSp(estimatedSp)} SP estimated, ${formatSp(revisedSp)} SP revised`,
  }));
}

/**
 * Why sprints are incomplete, one line per sprint and repository: a milestone closed by hand gives
 * a warning for each of its tasks.
 */
export function missingRecords(
  { sprints, warnings }: SprintTrends,
  repoLabel: (repo: RepoRef) => string,
): { readonly code: string; readonly message: string }[] {
  const groups = new Map<
    string,
    { sprint: number; repo: RepoRef; tasks: string[]; summary: string[] }
  >();
  for (const warning of warnings) {
    const repo = 'task' in warning ? warning.task.repo : warning.repo;
    const key = `${String(warning.sprint)} ${repoKey(repo)}`;
    const group = groups.get(key) ?? { sprint: warning.sprint, repo, tasks: [], summary: [] };
    groups.set(key, group);
    switch (warning.code) {
      case 'missing-closing':
        group.tasks.push(`#${String(warning.task.number)}`);
        break;
      case 'missing-summary':
        group.summary.push('no closing summary');
        break;
      case 'corrupted-summary':
        group.summary.push('the closing summary cannot be read');
        break;
      default:
        warning satisfies never;
    }
  }
  return [...groups.values()].map(({ sprint, repo, tasks, summary }) => {
    const name = sprints.find((one) => one.sprint === sprint)?.name ?? `Sprint ${String(sprint)}`;
    const count = plural(tasks.length, 'task', 'tasks');
    const parts = [
      ...summary,
      ...(tasks.length === 0 ? [] : [`${count} without closing values (${tasks.join(', ')})`]),
    ];
    return {
      code: 'missing-records',
      message: `${name}, ${repoLabel(repo)}: ${parts.join(', ')}.`,
    };
  });
}
