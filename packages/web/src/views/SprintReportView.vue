<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import ReportFilterBar from '../components/sprints/ReportFilterBar.vue';
import WarningList from '../components/sprints/WarningList.vue';
import {
  COMMENT_KINDS,
  SPRINT_STATES,
  hasReportFilters,
  reportFiltersToQuery,
  rowKey,
  sprintDates,
  sprintTotals,
  statusLabel,
  uniqueByMessage,
} from '../components/sprints/sprints.js';
import { useSprintReport } from '../components/sprints/useSprintReport.js';
import { formatSp, taskPath } from '../components/task/task.js';
import AppIcon from '../components/ui/AppIcon.vue';
import AppPill from '../components/ui/AppPill.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';

/**
 * `/sprints/:number/report`: the meeting report of a sprint (v1 `SprintMeetingView`), one table
 * row per task with every report column, filtered (filters kept in the URL query). For an active
 * sprint the end values read `-`. Read only, and never the Definition of Done.
 */
const { number, report, repos, filters, knownTypes, knownAssignees, loadError, loading } =
  useSprintReport();

const rows = computed(() => report.value?.rows ?? []);
const totals = computed(() => sprintTotals(rows.value));
const sprintLink = computed(() => ({
  path: `/sprints/${String(number.value)}`,
  query: reportFiltersToQuery(filters.value),
}));
const warnings = computed(() =>
  uniqueByMessage([...(report.value?.sprintWarnings ?? []), ...(report.value?.warnings ?? [])]),
);

const COLUMNS = [
  'Repository',
  'Issue',
  'Title',
  'Type',
  'Assignee',
  'Status at start',
  'Status at end',
  'Expected status',
  'Comments',
  'Estimated SP at start',
  'Planned SP',
  'Done SP',
  'Remaining SP',
  'Revised total',
] as const;
/** Columns of numbers, aligned right. */
const NUMERIC = new Set<string>(COLUMNS.slice(9));
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="view-sprint-report">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
      <h2 class="m-0 text-base font-semibold" data-testid="report-name">
        Sprint {{ number }} · meeting report
      </h2>
      <template v-if="report">
        <AppPill :tone="SPRINT_STATES[report.state].tone" data-testid="report-state">{{
          SPRINT_STATES[report.state].label
        }}</AppPill>
        <span class="text-[13px] text-text-secondary" data-testid="report-dates">{{
          sprintDates(report)
        }}</span>
      </template>
      <span class="flex-1" />
      <RouterLink
        :to="sprintLink"
        class="inline-flex items-center gap-1 text-[13px] font-semibold text-accent-text"
        data-testid="report-sprint-link"
      >
        <AppIcon name="sprints" :size="14" />
        Sprint {{ number }}
      </RouterLink>
    </div>

    <ReportFilterBar
      v-model="filters"
      :repos="repos"
      :types="knownTypes"
      :assignees="knownAssignees"
    />

    <WarningList
      title="Some values of the sprint history need a check."
      :warnings="warnings"
      data-testid="report-warnings"
    />
    <WarningList
      title="Some repositories cannot be read: their tasks are missing."
      :warnings="report?.repoWarnings ?? []"
      data-testid="repo-warnings"
    />
    <ErrorBanner v-if="loadError" :error="loadError" title="The report cannot be read." />

    <p v-if="report === null && loading" class="m-0 text-[13px] text-text-muted">Loading…</p>
    <EmptyState
      v-else-if="report !== null && rows.length === 0"
      :title="hasReportFilters(filters) ? 'No task matches the filters' : 'No task in this sprint'"
      icon="meeting"
      data-testid="report-empty"
    />
    <div
      v-else-if="report !== null"
      class="overflow-x-auto rounded-card border border-border bg-surface"
    >
      <table class="w-full border-collapse text-[13px]" data-testid="report-table">
        <thead>
          <tr class="border-b border-border text-left align-bottom text-xs text-text-muted">
            <th
              v-for="column in COLUMNS"
              :key="column"
              class="px-2.5 py-2 font-semibold"
              :class="NUMERIC.has(column) ? 'text-right' : ''"
              data-testid="report-column"
            >
              {{ column }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in rows"
            :key="rowKey(row)"
            class="border-b border-border align-top last:border-b-0"
            data-testid="report-row"
          >
            <td class="px-2.5 py-2 whitespace-nowrap text-text-secondary">
              {{ row.ref.repo.path }}
            </td>
            <td class="px-2.5 py-2 font-mono text-xs whitespace-nowrap">
              <a v-if="row.webUrl" :href="row.webUrl" target="_blank" rel="noopener noreferrer"
                >#{{ row.ref.number }}</a
              >
              <template v-else>#{{ row.ref.number }}</template>
            </td>
            <td class="min-w-48 px-2.5 py-2">
              <RouterLink
                :to="taskPath(`${row.ref.repo.path}#${row.ref.number}`)"
                class="font-semibold text-text hover:text-accent-text"
                >{{ row.title || '(untitled)' }}</RouterLink
              >
            </td>
            <td class="px-2.5 py-2 whitespace-nowrap">{{ row.type ?? '-' }}</td>
            <td class="px-2.5 py-2 whitespace-nowrap">{{ row.assignee ?? '-' }}</td>
            <td class="px-2.5 py-2 whitespace-nowrap">{{ statusLabel(row.statusAtStart) }}</td>
            <td class="px-2.5 py-2 whitespace-nowrap">{{ statusLabel(row.statusAtEnd) }}</td>
            <td class="px-2.5 py-2 whitespace-nowrap">{{ statusLabel(row.expectedStatus) }}</td>
            <td class="min-w-56 px-2.5 py-2">
              <template v-if="row.comments.length === 0">-</template>
              <p
                v-for="(comment, index) in row.comments"
                :key="index"
                class="m-0"
                data-testid="report-comment"
                :data-kind="comment.kind"
              >
                <strong class="font-semibold">{{ COMMENT_KINDS[comment.kind] }}:</strong>
                {{ comment.text }}
              </p>
            </td>
            <td class="px-2.5 py-2 text-right tabular-nums">
              {{ formatSp(row.estimatedSpAtStart) }}
            </td>
            <td class="px-2.5 py-2 text-right tabular-nums">{{ formatSp(row.plannedSp) }}</td>
            <td class="px-2.5 py-2 text-right tabular-nums">{{ formatSp(row.doneSp) }}</td>
            <td class="px-2.5 py-2 text-right tabular-nums">{{ formatSp(row.remainingSp) }}</td>
            <td class="px-2.5 py-2 text-right tabular-nums">{{ formatSp(row.revisedTotal) }}</td>
          </tr>
        </tbody>
        <tfoot>
          <tr
            class="border-t border-border-strong text-xs font-semibold"
            data-testid="report-totals"
          >
            <td class="px-2.5 py-2" colspan="9">
              {{ rows.length }} task{{ rows.length === 1 ? '' : 's' }}
            </td>
            <td class="px-2.5 py-2" />
            <td class="px-2.5 py-2 text-right tabular-nums">{{ formatSp(totals.plannedSp) }}</td>
            <td class="px-2.5 py-2 text-right tabular-nums">{{ formatSp(totals.doneSp) }}</td>
            <td class="px-2.5 py-2" colspan="2" />
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
</template>
