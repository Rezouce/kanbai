<script setup lang="ts">
import { computed, useId } from 'vue';
import { useRepoNames } from '../../composables/useRepoNames.js';
import { formatSp } from '../task/task.js';
import WarningList from '../ui/WarningList.vue';
import TrendChart from './TrendChart.vue';
import {
  estimateGapPoints,
  formatPercent,
  missingRecords,
  notPlannedPoints,
  velocityPoints,
  type SprintTrends,
} from './trends.js';

/**
 * The trends of the last closed sprints: velocity, Not planned share and estimate gap, as charts
 * and as a table.
 */
const props = defineProps<{
  trends: SprintTrends;
  /** A followed repository cannot be read: the screen already warns about it. */
  unreadable: boolean;
}>();

const { repoLabel } = useRepoNames();
const headingId = useId();
const sprints = computed(() => props.trends.sprints);
const known = computed(() => sprints.value.some((sprint) => sprint.figures !== null));
const incomplete = computed(() => sprints.value.some((sprint) => sprint.figures?.incomplete));
const warnings = computed(() => missingRecords(props.trends, repoLabel));

const message = computed(() => {
  if (!known.value && props.unreadable) {
    return 'No trends while a repository cannot be read: its story points would be missing.';
  }
  if (sprints.value.length === 0) return 'No closed sprint yet: the trends start with the first.';
  if (!known.value) {
    return 'No trends: the closed sprints have no closing values that can be read.';
  }
  if (sprints.value.length === 1) {
    return 'One closed sprint so far: the charts start with the second.';
  }
  return null;
});
</script>

<template>
  <section class="flex flex-col gap-2" :aria-labelledby="headingId" data-testid="sprint-trends">
    <h2 :id="headingId" class="m-0 text-sm font-semibold">Trends of the closed sprints</h2>
    <p
      v-if="message !== null"
      class="m-0 text-[13px] text-text-secondary"
      data-testid="trends-message"
    >
      {{ message }}
    </p>
    <WarningList
      title="Closing records are missing or cannot be read."
      :warnings="warnings"
      data-testid="trends-warnings"
    />
    <template v-if="known">
      <div
        v-if="sprints.length > 1"
        class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,18rem),1fr))] gap-3"
      >
        <TrendChart
          title="Velocity"
          description="Done SP, planned or not"
          :points="velocityPoints(sprints)"
          :min-range="1"
          data-testid="trend-velocity"
        />
        <TrendChart
          title="Not planned (%)"
          description="Share of the Done SP that was not planned"
          :points="notPlannedPoints(sprints)"
          :min-range="1"
          data-testid="trend-not-planned"
        />
        <TrendChart
          title="Estimate gap (%)"
          description="Revised total against the estimate at start: + took more"
          :points="estimateGapPoints(sprints)"
          :min-range="0.2"
          data-testid="trend-estimate-gap"
        />
      </div>
      <p
        v-if="incomplete"
        class="m-0 text-xs text-text-secondary"
        data-testid="trends-incomplete-note"
      >
        * Incomplete: tasks may be missing from the figures of the marked sprints.
      </p>
      <details :open="sprints.length === 1" data-testid="trends-details">
        <summary class="cursor-pointer text-xs font-semibold text-accent-text">
          Figures as a table
        </summary>
        <div class="mt-2 overflow-x-auto rounded-card border border-border bg-surface">
          <table class="w-full border-collapse text-[13px]" data-testid="trends-table">
            <thead>
              <tr class="border-b border-border text-xs text-text-secondary">
                <th scope="col" class="px-3 py-2 text-left font-semibold">Sprint</th>
                <th scope="col" class="px-3 py-2 text-left font-semibold">Closed</th>
                <th scope="col" class="px-3 py-2 text-right font-semibold">Done SP</th>
                <th scope="col" class="px-3 py-2 text-right font-semibold">Not planned SP</th>
                <th scope="col" class="px-3 py-2 text-right font-semibold">Not planned share</th>
                <th scope="col" class="px-3 py-2 text-right font-semibold">Estimated SP</th>
                <th scope="col" class="px-3 py-2 text-right font-semibold">Revised SP</th>
                <th scope="col" class="px-3 py-2 text-right font-semibold">Estimate gap</th>
              </tr>
            </thead>
            <tbody class="tabular-nums">
              <tr
                v-for="{ sprint, name, closedOn, figures } in sprints"
                :key="sprint"
                class="border-b border-border last:border-b-0"
                :data-testid="`trend-row-${sprint}`"
              >
                <th scope="row" class="px-3 py-2 text-left font-semibold whitespace-nowrap">
                  {{ name }}{{ figures?.incomplete ? ' (incomplete)' : '' }}
                </th>
                <td class="px-3 py-2 whitespace-nowrap">{{ closedOn ?? '-' }}</td>
                <td v-if="figures === null" colspan="6" class="px-3 py-2 text-right">
                  Cannot be read
                </td>
                <template v-else>
                  <td class="px-3 py-2 text-right">{{ formatSp(figures.doneSp) }}</td>
                  <td class="px-3 py-2 text-right">{{ formatSp(figures.notPlannedDoneSp) }}</td>
                  <td class="px-3 py-2 text-right">{{ formatPercent(figures.notPlannedShare) }}</td>
                  <td class="px-3 py-2 text-right">
                    {{ formatSp(figures.estimateGap.estimatedSp) }}
                  </td>
                  <td class="px-3 py-2 text-right">
                    {{ formatSp(figures.estimateGap.revisedSp) }}
                  </td>
                  <td class="px-3 py-2 text-right">
                    {{ formatPercent(figures.estimateGap.ratio, true) }}
                  </td>
                </template>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="m-0 mt-2 text-xs text-text-secondary" data-testid="trends-estimate-note">
          Estimated and Revised SP leave out the Abandoned tasks and those without an estimate at
          start.
        </p>
      </details>
    </template>
  </section>
</template>
