<script setup lang="ts">
import { computed } from 'vue';
import type { TrendPoint } from './trends.js';

/**
 * One figure of the closed sprints as columns from a zero baseline, oldest first. Every column
 * carries its value, so there is no axis. Screen readers get a list of sentences.
 */
const props = defineProps<{
  title: string;
  description: string;
  points: readonly TrendPoint[];
  /** The least range the height stands for, so that small values do not look large. */
  minRange: number;
}>();

const PLOT_HEIGHT = 80;
const LABEL_HEIGHT = 18;

const scale = computed(() => {
  const values = props.points.map((point) => point.value ?? 0);
  const min = Math.min(0, ...values);
  const max = Math.max(0, ...values, min + props.minRange);
  const perUnit = PLOT_HEIGHT / (max - min);
  const below = min < 0 ? LABEL_HEIGHT : 0;
  return {
    perUnit,
    baseline: LABEL_HEIGHT + max * perUnit,
    height: LABEL_HEIGHT + PLOT_HEIGHT + below,
  };
});

const columns = computed(() =>
  props.points.map((point) => {
    const { perUnit, baseline } = scale.value;
    const size = Math.abs(point.value ?? 0) * perUnit;
    const negative = (point.value ?? 0) < 0;
    return {
      point,
      negative,
      size,
      barTop: negative ? baseline : baseline - size,
      labelTop: negative ? baseline + size : baseline - size - LABEL_HEIGHT,
      sentence: `${point.name}: ${point.detail}${point.incomplete ? ' (incomplete)' : ''}`,
    };
  }),
);
</script>

<template>
  <figure class="m-0 min-w-0 rounded-card border border-border bg-surface px-3 py-2.5">
    <figcaption>
      <span class="block text-[13px] font-semibold">{{ title }}</span>
      <span class="block text-xs text-text-secondary">{{ description }}</span>
    </figcaption>
    <ol class="m-0 mt-2 flex list-none p-0">
      <li
        v-for="column in columns"
        :key="column.point.sprint"
        class="min-w-0 flex-1 text-center text-[11px]"
        :title="column.sentence"
        data-testid="trend-column"
        :data-sprint="column.point.sprint"
      >
        <span class="sr-only">{{ column.sentence }}</span>
        <div aria-hidden="true">
          <div class="relative" :style="{ height: `${scale.height}px` }">
            <div
              v-if="column.size > 0"
              class="absolute left-1/2 w-3/5 max-w-6 -translate-x-1/2 bg-accent forced-colors:bg-[CanvasText]"
              :class="[
                column.negative ? 'rounded-b-[4px]' : 'rounded-t-[4px]',
                column.point.incomplete ? 'opacity-50' : '',
              ]"
              :style="{ top: `${column.barTop}px`, height: `${column.size}px` }"
              data-testid="trend-bar"
            />
            <div
              class="absolute inset-x-0 border-t border-border-strong"
              :style="{ top: `${scale.baseline}px` }"
            />
            <span
              class="absolute inset-x-0 leading-4.5 whitespace-nowrap text-text"
              :style="{ top: `${column.labelTop}px` }"
              data-testid="trend-value"
              >{{ column.point.text }}{{ column.point.incomplete ? '*' : '' }}</span
            >
          </div>
          <span class="block pt-0.5 text-text-secondary">S{{ column.point.sprint }}</span>
        </div>
      </li>
    </ol>
  </figure>
</template>
