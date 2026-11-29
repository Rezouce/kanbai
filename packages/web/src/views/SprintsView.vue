<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, shallowRef } from 'vue';
import { RouterLink } from 'vue-router';
import { ApiError } from '../api.js';
import WarningList from '../components/sprints/WarningList.vue';
import {
  SPRINT_STATES,
  activeSprintOf,
  repoFilterValue,
  sprintDates,
  sprintEndpoint,
  sprintTotals,
  type Sprint,
  type SprintListBody,
  type SprintTotals,
} from '../components/sprints/sprints.js';
import { formatSp } from '../components/task/task.js';
import AppIcon from '../components/ui/AppIcon.vue';
import AppPill from '../components/ui/AppPill.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';
import { useRepoNames } from '../composables/useRepoNames.js';

/**
 * `/sprints`: every sprint, highest number first, with its state, dates, repositories and story
 * points, the sprint warnings, and the button to start a sprint or to close the active one. The
 * story points come from the report of each sprint, read a few at a time after the list.
 */
const listApi = useApi();
const reportApi = useApi();
const { repoLabel } = useRepoNames();

const body = shallowRef<SprintListBody | null>(null);
const loadError = shallowRef<ApiError | null>(null);
/** Story points of each sprint by number, or why they cannot be read. */
const totals = reactive(new Map<number, SprintTotals | ApiError>());

/** Set when the screen unmounts: the reports not read yet are dropped. */
let left = false;

/** Reports read at the same time, so a long history does not flood the forge. */
const CONCURRENT_REPORTS = 3;

const sprints = computed<readonly Sprint[]>(() => body.value?.sprints ?? []);
const active = computed(() => activeSprintOf(sprints.value));
const repoWarnings = computed(() => body.value?.repoWarnings ?? []);
const sprintWarnings = computed(() => body.value?.warnings ?? []);

async function loadTotals(list: readonly Sprint[]): Promise<void> {
  const queue = [...list];
  const worker = async (): Promise<void> => {
    for (let next = queue.shift(); next !== undefined && !left; next = queue.shift()) {
      const number = next.number;
      try {
        const report = await reportApi.send((api) =>
          sprintEndpoint(api).report.$get({ param: { number: String(number) }, query: {} }),
        );
        totals.set(number, sprintTotals(report.rows));
      } catch (error) {
        totals.set(number, ApiError.from(error));
      }
    }
  };
  await Promise.all(Array.from({ length: CONCURRENT_REPORTS }, worker));
}

async function load(): Promise<void> {
  try {
    body.value = await listApi.send((api) => api.api.sprints.$get());
  } catch (error) {
    loadError.value = ApiError.from(error);
    return;
  }
  loadError.value = null;
  void loadTotals(body.value.sprints);
}

onMounted(() => void load());
// After a Refresh or a navigation, the screen that left reads no more reports.
onBeforeUnmount(() => {
  left = true;
});

/** Each sprint with its story points: `null` while they are read, or why they cannot be. */
const rows = computed(() =>
  sprints.value.map((sprint) => {
    const read = totals.get(sprint.number);
    return {
      sprint,
      totals: read === undefined || read instanceof ApiError ? null : read,
      error: read instanceof ApiError ? read : null,
    };
  }),
);
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="view-sprints">
    <div class="flex flex-wrap items-center gap-2">
      <RouterLink
        v-if="body !== null && active === null"
        to="/sprints/start"
        class="inline-flex min-h-8 items-center gap-1.5 rounded-control border border-accent bg-accent px-3 text-[13px] font-medium text-on-accent no-underline hover:bg-accent-hover"
        data-testid="sprint-start-link"
      >
        <AppIcon name="plus" />
        Start a sprint
      </RouterLink>
      <RouterLink
        v-else-if="active !== null"
        to="/sprints/close"
        class="inline-flex min-h-8 items-center gap-1.5 rounded-control border border-accent bg-accent px-3 text-[13px] font-medium text-on-accent no-underline hover:bg-accent-hover"
        data-testid="sprint-close-link"
      >
        <AppIcon name="lock" />
        Close Sprint {{ active.number }}
      </RouterLink>
      <span class="flex-1" />
      <span v-if="body !== null" class="text-xs text-text-muted" data-testid="sprints-count">
        {{ sprints.length }} sprint{{ sprints.length === 1 ? '' : 's' }}
      </span>
    </div>

    <WarningList
      title="The sprint milestones disagree."
      :warnings="sprintWarnings"
      data-testid="sprint-warnings"
    />
    <WarningList
      :title="
        repoWarnings.length === 1
          ? 'One repository cannot be read: its sprints are missing.'
          : `${repoWarnings.length} repositories cannot be read: their sprints are missing.`
      "
      :warnings="repoWarnings"
      data-testid="repo-warnings"
    />
    <ErrorBanner v-if="loadError" :error="loadError" title="The sprints cannot be read." />

    <p v-if="body === null && listApi.loading.value" class="m-0 text-[13px] text-text-muted">
      Loading…
    </p>
    <EmptyState
      v-else-if="body !== null && sprints.length === 0"
      title="No sprint yet"
      icon="sprints"
      data-testid="sprints-empty"
    >
      <template #description>
        <p class="m-0">
          A sprint is a <code class="font-mono text-xs">Sprint N</code> milestone in the followed
          repositories. Start one from the backlog tasks that are Ready.
        </p>
      </template>
    </EmptyState>
    <div
      v-else-if="body !== null"
      class="overflow-x-auto rounded-card border border-border bg-surface"
    >
      <table class="w-full border-collapse text-[13px]" data-testid="sprints-table">
        <thead>
          <tr class="border-b border-border text-left text-xs text-text-muted">
            <th class="px-3 py-2 font-semibold">Sprint</th>
            <th class="px-3 py-2 font-semibold">State</th>
            <th class="px-3 py-2 font-semibold">Dates</th>
            <th class="px-3 py-2 font-semibold">Repositories</th>
            <th class="px-3 py-2 text-right font-semibold">Planned SP</th>
            <th class="px-3 py-2 text-right font-semibold">Done SP</th>
            <th class="px-3 py-2 font-semibold"><span class="sr-only">Links</span></th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="{ sprint, totals: sp, error } in rows"
            :key="sprint.number"
            class="border-b border-border last:border-b-0"
            :data-testid="`sprint-row-${sprint.number}`"
          >
            <td class="px-3 py-2 font-semibold">
              <RouterLink
                :to="`/sprints/${sprint.number}`"
                class="text-text hover:text-accent-text"
                data-testid="sprint-link"
                >Sprint {{ sprint.number }}</RouterLink
              >
            </td>
            <td class="px-3 py-2">
              <span class="inline-flex flex-wrap gap-1">
                <AppPill :tone="SPRINT_STATES[sprint.state].tone" data-testid="sprint-state">{{
                  SPRINT_STATES[sprint.state].label
                }}</AppPill>
                <AppPill
                  v-if="active?.number === sprint.number && sprint.state !== 'active'"
                  tone="accent"
                  data-testid="sprint-active"
                  >Active</AppPill
                >
              </span>
            </td>
            <td class="px-3 py-2 whitespace-nowrap" data-testid="sprint-dates">
              {{ sprintDates(sprint) }}
            </td>
            <td class="px-3 py-2" data-testid="sprint-repos">
              <ul class="m-0 flex list-none flex-col gap-0.5 p-0">
                <li v-for="entry in sprint.repos" :key="repoFilterValue(entry.repo)">
                  {{ repoLabel(entry.repo) }}
                  <span v-if="sprint.state === 'mixed'" class="text-xs text-text-muted"
                    >({{ entry.state }})</span
                  >
                </li>
              </ul>
            </td>
            <td
              v-if="error"
              colspan="2"
              class="px-3 py-2 text-right text-xs text-danger-text"
              data-testid="sprint-totals-error"
            >
              {{ error.message }}
            </td>
            <template v-else>
              <td class="px-3 py-2 text-right tabular-nums" data-testid="sprint-planned-sp">
                {{ sp === null ? '…' : formatSp(sp.plannedSp) }}
              </td>
              <td class="px-3 py-2 text-right tabular-nums" data-testid="sprint-done-sp">
                {{ sp === null ? '…' : formatSp(sp.doneSp) }}
                <span
                  v-if="sp !== null && sp.notPlannedDoneSp > 0"
                  class="block text-xs text-text-muted"
                  data-testid="sprint-not-planned-sp"
                  >incl. {{ formatSp(sp.notPlannedDoneSp) }} Not planned</span
                >
              </td>
            </template>
            <td class="px-3 py-2 text-right whitespace-nowrap">
              <RouterLink
                :to="`/sprints/${sprint.number}/report`"
                class="inline-flex items-center gap-1 text-xs font-semibold text-accent-text"
                data-testid="sprint-report-link"
              >
                <AppIcon name="meeting" :size="14" />
                Meeting report
              </RouterLink>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
