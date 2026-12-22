import { formatSp } from '../task/task.js';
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

/** `21%`, `+20%` when `signed`, `-` for null. */
export function formatPercent(ratio: number | null, signed = false): string {
  if (ratio === null) return '-';
  const percent = Math.round(ratio * 100);
  return `${signed && percent > 0 ? '+' : ''}${String(percent)}%`;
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
    text: formatPercent(notPlannedShare),
    detail:
      notPlannedShare === null
        ? 'no story point done'
        : `${formatPercent(notPlannedShare)}, ${formatSp(notPlannedDoneSp)} of ${formatSp(doneSp)} SP done`,
  }));
}

export function estimateGapPoints(sprints: readonly SprintTrend[]): TrendPoint[] {
  return points(sprints, ({ estimateGap: { ratio, estimatedSp, revisedSp } }) => ({
    value: ratio,
    text: formatPercent(ratio, true),
    detail:
      ratio === null
        ? 'no estimated task to compare'
        : `${formatPercent(ratio, true)}, ${formatSp(estimatedSp)} SP estimated, ${formatSp(revisedSp)} SP revised`,
  }));
}
