/** Tones of `AppPill`. The tints are the v1 pill colors (types, priorities, statuses…). */
export type PillTone =
  | 'neutral'
  | 'accent'
  | 'success'
  | 'danger'
  | 'warning'
  | 'blue'
  | 'orange'
  | 'violet'
  | 'magenta'
  | 'aqua'
  | 'yellow';

/** Background and text classes of each tone, shared by `AppPill` and the pill-shaped selects. */
export const PILL_TONES: Record<PillTone, string> = {
  neutral: 'bg-surface-hover text-text-secondary',
  accent: 'bg-accent-soft text-accent-text',
  success: 'bg-success-soft text-success-text',
  danger: 'bg-danger-soft text-danger-text',
  warning: 'bg-warning-soft text-warning-text',
  blue: 'bg-tint-blue-bg text-tint-blue-fg',
  orange: 'bg-tint-orange-bg text-tint-orange-fg',
  violet: 'bg-tint-violet-bg text-tint-violet-fg',
  magenta: 'bg-tint-magenta-bg text-tint-magenta-fg',
  aqua: 'bg-tint-aqua-bg text-tint-aqua-fg',
  yellow: 'bg-tint-yellow-bg text-tint-yellow-fg',
};
