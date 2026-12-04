<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { formatDateTime, type TaskDetail } from './task.js';
import { formatDuration, trackedHours } from './time.js';

/**
 * Working hours tracked on the task: the total, whether it counts now, and each tracked period. A
 * task is tracked while it is In progress, neither paused nor blocked; only working hours count
 * (Monday to Friday, 09:00 to 17:00). The forge history is the record. While it runs, the total
 * moves every 30 seconds.
 */
const props = defineProps<{ task: TaskDetail }>();

const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | null = null;

watch(
  () => props.task.timeTracking.running,
  (running) => {
    now.value = Date.now();
    if (timer !== null) clearInterval(timer);
    timer = running ? setInterval(() => (now.value = Date.now()), 30_000) : null;
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  if (timer !== null) clearInterval(timer);
});

const periods = computed(() => props.task.timeTracking.intervals);
const total = computed(() => trackedHours(periods.value, now.value));

const state = computed(() => {
  if (props.task.timeTracking.running) return { label: 'Tracking', dot: 'bg-success' };
  if (props.task.status === 'in-progress' && props.task.blocked) {
    return { label: 'Blocked', dot: 'bg-danger' };
  }
  if (props.task.paused) return { label: 'Paused', dot: 'bg-warning' };
  return { label: 'Not tracked', dot: 'bg-border-strong' };
});

/** Most recent first, at most 5: the forge keeps the rest. */
const recent = computed(() =>
  [...periods.value]
    .reverse()
    .slice(0, 5)
    .map((period) => ({
      key: period.from,
      from: formatDateTime(period.from),
      to: period.to === null ? 'now' : formatDateTime(period.to),
      duration: formatDuration(trackedHours([period], now.value)),
    })),
);
</script>

<template>
  <section
    class="flex flex-col gap-2 rounded-card border border-border bg-surface p-4"
    aria-label="Time tracking"
    data-testid="task-time"
  >
    <div class="flex items-center justify-between gap-2">
      <h3 class="m-0 text-[13px] font-semibold text-text-secondary">Time tracked</h3>
      <span
        class="inline-flex items-center gap-1.5 text-[12px] text-text-muted"
        data-testid="task-time-state"
      >
        <span class="size-2 rounded-full" :class="state.dot" aria-hidden="true" />
        {{ state.label }}
      </span>
    </div>
    <p class="m-0 text-xl font-semibold text-text tabular-nums" data-testid="task-time-total">
      {{ formatDuration(total) }}
    </p>
    <ul
      v-if="recent.length > 0"
      class="m-0 flex list-none flex-col gap-1 p-0 text-[12px] text-text-secondary"
      data-testid="task-time-periods"
    >
      <li v-for="period in recent" :key="period.key" class="flex justify-between gap-2">
        <span>{{ period.from }} → {{ period.to }}</span>
        <span class="text-text-muted tabular-nums">{{ period.duration }}</span>
      </li>
    </ul>
    <p class="m-0 text-[12px] text-text-muted">
      Counts working hours (Mon–Fri, 9:00–17:00) while the task is In progress, neither paused nor
      blocked. Pause it when you switch to another task; on the forge, add the
      <code>paused</code> label.
    </p>
  </section>
</template>
