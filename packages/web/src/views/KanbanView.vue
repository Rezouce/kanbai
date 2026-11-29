<script setup lang="ts">
import { computed, nextTick, onMounted, ref, shallowRef, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { ApiError } from '../api.js';
import BacklogFilterBar from '../components/backlog/BacklogFilterBar.vue';
import {
  hasFilters,
  repoKey,
  type BacklogFilters,
  type FilterGroup,
} from '../components/backlog/backlog.js';
import KanbanCard from '../components/kanban/KanbanCard.vue';
import {
  COLUMNS,
  KANBAN_STATUSES,
  byColumn,
  kanbanFiltersFromQuery,
  kanbanFiltersToQuery,
  type ActiveSprint,
} from '../components/kanban/kanban.js';
import type { FollowedRepository } from '../components/repositories/repositories.js';
import AppButton from '../components/ui/AppButton.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';

/**
 * `/kanban`: the tasks of the active sprint in three columns (To do, In progress, Done), in
 * backlog order, filtered like the backlog (filters kept in the URL query). No drag and drop:
 * each card has an actions menu.
 */
const route = useRoute();
const router = useRouter();
const board = useApi();
const reposApi = useApi();

const active = ref<ActiveSprint | null>(null);
const repos = ref<readonly FollowedRepository[]>([]);
/** Assignees seen on the board, so that filtering on one keeps the others as choices. */
const knownAssignees = ref(new Map<string, string>());
/** Types seen on the board, added to those of the repository rules. */
const knownTypes = ref(new Set<string>());
const notice = ref<string | null>(null);
const actionError = shallowRef<ApiError | null>(null);
/** Why the latest board read failed. A stale request never sets it. */
const loadError = shallowRef<ApiError | null>(null);

const filters = computed<BacklogFilters>({
  get: () => kanbanFiltersFromQuery(route.query),
  set: (next) => void router.replace({ query: kanbanFiltersToQuery(next) }),
});

const sprint = computed(() => active.value?.sprint ?? null);
const columns = computed(() => byColumn(active.value?.tasks ?? []));
const sprintWarnings = computed(() => active.value?.sprintWarnings ?? []);
const repoWarnings = computed(() => active.value?.warnings ?? []);

const reportLink = computed(() =>
  sprint.value === null
    ? null
    : {
        path: `/sprints/${String(sprint.value.number)}/report`,
        query: kanbanFiltersToQuery(filters.value),
      },
);

/** Story points of the Done column over those of the board, as v1 shows them. */
const progress = computed(() => {
  let done = 0;
  let total = 0;
  for (const item of active.value?.tasks ?? []) {
    const points = item.estimate ?? 0;
    total += points;
    if (item.status === 'done') done += points;
  }
  const percent = total === 0 ? 0 : Math.round((done / total) * 100);
  return { done, total, percent };
});

const groups = computed<FilterGroup[]>(() => {
  const types = new Set(knownTypes.value);
  for (const item of repos.value) {
    if (item.rules.status === 'ok')
      for (const type of Object.keys(item.rules.rules.types)) types.add(type);
  }
  const assignees = [...knownAssignees.value.entries()].sort(([a], [b]) => a.localeCompare(b));
  return [
    {
      key: 'repo',
      title: 'Repository',
      choices: repos.value.map((item) => ({
        value: repoKey(item.repo),
        label: repoKey(item.repo),
      })),
    },
    {
      key: 'type',
      title: 'Type',
      choices: [
        ...[...types].sort().map((type) => ({ value: type, label: type })),
        { value: '', label: 'No type' },
      ],
    },
    {
      key: 'assignee',
      title: 'Assignee',
      choices: [
        { value: '', label: 'Unassigned' },
        ...assignees.map(([login, label]) => ({ value: login, label })),
      ],
    },
    { key: 'status', title: 'Status', choices: KANBAN_STATUSES },
  ];
});

let latest = 0;

async function loadBoard(): Promise<void> {
  const request = ++latest;
  const query = kanbanFiltersToQuery(filters.value) as Record<string, string[]>;
  let body;
  try {
    body = await board.send<ActiveSprint>((api) => api.api.sprints.active.$get({ query }));
  } catch (error) {
    if (request === latest) loadError.value = ApiError.from(error);
    return;
  }
  // A newer request (filters changed meanwhile) wins.
  if (request !== latest) return;
  loadError.value = null;
  active.value = body;
  const assignees = new Map(knownAssignees.value);
  const types = new Set(knownTypes.value);
  for (const item of body.tasks) {
    if (item.assignee !== null) {
      const { login, name } = item.assignee;
      assignees.set(login, name === null ? login : `${name} (${login})`);
    }
    if (item.type !== null) types.add(item.type);
  }
  knownAssignees.value = assignees;
  knownTypes.value = types;
}

async function loadRepos(): Promise<void> {
  const body = await reposApi.call((api) => api.api.repos.$get());
  if (body !== undefined) repos.value = body.repos;
}

watch(
  () => route.query,
  () => void loadBoard(),
);

onMounted(() => {
  void loadRepos();
  void loadBoard();
});

function onUpdated(ref: string, message: string): void {
  actionError.value = null;
  notice.value = message;
  void reloadAndFocus(ref);
}

function onFailed(ref: string, error: ApiError): void {
  notice.value = null;
  actionError.value = error;
  // The refusal may come from a stale board (changed on the forge): read it again.
  void reloadAndFocus(ref);
}

/**
 * Reads the board again, then gives the focus back to the menu button of the task's card: a card
 * that changed column is a new element, and the focus would fall to the page.
 */
async function reloadAndFocus(ref: string): Promise<void> {
  await loadBoard();
  await nextTick();
  const active = document.activeElement;
  if (active !== null && active !== document.body && active.isConnected) return;
  const card = [...document.querySelectorAll<HTMLElement>('[data-testid="kanban-card"]')].find(
    (element) => element.dataset.ref === ref,
  );
  card?.querySelector<HTMLElement>('[data-testid="card-menu-button"]')?.focus();
}

function clearFilters(): void {
  filters.value = kanbanFiltersFromQuery({});
}
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="view-kanban">
    <BacklogFilterBar v-model="filters" :groups="groups" />

    <ul
      v-if="sprintWarnings.length > 0"
      role="status"
      class="m-0 flex list-none flex-col gap-1 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="sprint-warnings"
    >
      <li
        v-for="(warning, index) in sprintWarnings"
        :key="index"
        class="flex items-start gap-2"
        data-testid="sprint-warning"
        :data-code="warning.code"
      >
        <AppIcon name="alert" class="mt-0.5 shrink-0" />{{ warning.message }}
      </li>
    </ul>
    <div
      v-if="repoWarnings.length > 0"
      role="status"
      class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="repo-warnings"
    >
      <AppIcon name="alert" class="mt-0.5" />
      <div class="flex min-w-0 flex-1 flex-col gap-1">
        <ul class="m-0 list-none p-0">
          <li
            v-for="(warning, index) in repoWarnings"
            :key="index"
            data-testid="repo-warning"
            :data-code="warning.code"
          >
            {{ warning.message }}
          </li>
        </ul>
        <RouterLink to="/repositories" class="font-semibold text-warning-text"
          >Open Repositories</RouterLink
        >
      </div>
    </div>

    <p
      v-if="notice"
      role="status"
      class="m-0 rounded-control border border-border bg-success-soft px-3 py-2 text-[13px] text-success-text"
      data-testid="kanban-notice"
    >
      {{ notice }}
    </p>
    <ErrorBanner v-if="actionError" :error="actionError" title="The change was refused." />
    <ErrorBanner v-if="loadError" :error="loadError" title="The Kanban cannot be read." />

    <p v-if="active === null && board.loading.value" class="m-0 text-[13px] text-text-muted">
      Loading…
    </p>
    <EmptyState
      v-else-if="active !== null && sprint === null"
      title="No active sprint"
      icon="sprints"
      data-testid="kanban-empty"
    >
      <template #description>
        <p class="m-0">The Kanban shows the tasks of the active sprint. Start one to fill it.</p>
      </template>
      <RouterLink
        to="/sprints/start"
        class="text-[13px] font-semibold text-accent-text"
        data-testid="kanban-start-sprint"
        >Start a sprint</RouterLink
      >
    </EmptyState>
    <template v-else-if="sprint !== null">
      <div class="flex flex-wrap items-center gap-3.5">
        <h2 class="m-0 text-xl font-semibold" data-testid="kanban-sprint">
          Sprint {{ sprint.number }}
        </h2>
        <div
          class="flex w-56 items-center gap-2"
          :title="`${progress.done} / ${progress.total} points done`"
          data-testid="kanban-progress"
        >
          <span
            class="h-2 flex-1 overflow-hidden rounded-full border border-border bg-surface"
            aria-hidden="true"
          >
            <span
              class="block h-full rounded-full bg-success"
              :style="{ width: `${progress.percent}%` }"
            />
          </span>
          <span class="text-xs text-text-secondary">{{ progress.percent }} %</span>
        </div>
        <span class="text-xs text-text-secondary"
          >{{ progress.done }} / {{ progress.total }} pts</span
        >
        <span class="flex-1" />
        <RouterLink
          v-if="reportLink"
          :to="reportLink"
          class="inline-flex min-h-8 items-center gap-1.5 rounded-control border border-border-strong bg-surface px-3 text-[13px] font-medium text-text no-underline hover:bg-surface-hover"
          data-testid="kanban-report-link"
          ><AppIcon name="meeting" />Meeting report</RouterLink
        >
      </div>

      <EmptyState
        v-if="active !== null && active.tasks.length === 0 && hasFilters(filters)"
        title="No task matches the filters"
        icon="kanban"
        data-testid="kanban-no-match"
      >
        <template #description>
          <p class="m-0">Change or clear the filters to see more tasks.</p>
        </template>
        <AppButton data-testid="kanban-clear" @click="clearFilters">Clear filters</AppButton>
      </EmptyState>

      <div
        v-else
        class="grid grid-cols-1 items-start gap-4 lg:grid-cols-3"
        data-testid="kanban-board"
      >
        <section
          v-for="column in COLUMNS"
          :key="column.key"
          class="min-w-0"
          :aria-labelledby="`kanban-column-${column.key}`"
          data-testid="kanban-column"
          :data-status="column.key"
        >
          <header class="mb-2.5 flex items-baseline gap-1 px-0.5">
            <h3
              :id="`kanban-column-${column.key}`"
              class="m-0 text-sm font-semibold"
              data-testid="kanban-column-title"
            >
              {{ column.title }}
            </h3>
            <span class="text-[13px] text-text-muted" data-testid="kanban-column-count"
              >· {{ columns[column.key].length }}</span
            >
          </header>
          <ul v-if="columns[column.key].length > 0" class="m-0 flex list-none flex-col gap-2.5 p-0">
            <KanbanCard
              v-for="item in columns[column.key]"
              :key="item.ref"
              :item="item"
              @updated="onUpdated"
              @failed="onFailed"
              @stale="reloadAndFocus"
            />
          </ul>
          <p
            v-else
            class="m-0 rounded-card border border-dashed border-border-strong p-4.5 text-center text-xs text-text-muted"
            data-testid="kanban-column-empty"
          >
            No task
          </p>
        </section>
      </div>
    </template>
  </div>
</template>
