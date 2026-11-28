<script setup lang="ts">
/** Small rounded label. The tints are the v1 pill colors (types, priorities, statuses…). */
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

withDefaults(defineProps<{ tone?: PillTone }>(), { tone: 'neutral' });

const TONES: Record<PillTone, string> = {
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
</script>

<template>
  <span
    class="inline-flex items-center gap-1 rounded-full px-2 text-[11px] leading-4.5 font-medium whitespace-nowrap"
    :class="TONES[tone]"
    :data-tone="tone"
  >
    <slot />
  </span>
</template>
