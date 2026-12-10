<script setup lang="ts">
import {
  computed,
  onBeforeUnmount,
  onMounted,
  ref,
  shallowRef,
  type WritableComputedRef,
} from 'vue';
import { RouterLink, useRouter, type LocationQueryRaw } from 'vue-router';
import { ApiError } from '../api.js';
import BacklogFilterBar from '../components/backlog/BacklogFilterBar.vue';
import BacklogRow from '../components/backlog/BacklogRow.vue';
import NewTaskDialog from '../components/backlog/NewTaskDialog.vue';
import TaskSprintMenu from '../components/backlog/TaskSprintMenu.vue';
import {
  BACKLOG_SORTS,
  DEFAULT_SORT,
  backlogFilterGroups,
  filtersFromQuery,
  filtersToQuery,
  hasFilters,
  repoKey,
  sortFromQuery,
  sortToQuery,
  taskRoute,
  typesByRepo,
  repoNames,
  withAssignees,
  type BacklogFilters,
  type BacklogItem,
  type BacklogSort,
  type BacklogWarning,
} from '../components/backlog/backlog.js';
import type { FollowedRepository } from '../components/repositories/repositories.js';
import { takeClosedSprint } from '../components/sprints/closed-sprint.js';
import type { SprintListBody } from '../components/sprints/sprints.js';
import WarningList from '../components/sprints/WarningList.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppLinkButton from '../components/ui/AppLinkButton.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';
import { useLatestRequest } from '../composables/useLatestRequest.js';
import { useQueryState } from '../composables/useQueryState.js';

/**
 * `/backlog`: the open tasks of every followed repository, filtered and sorted (filters and sort
 * kept in the URL query), with task creation; each row opens its task and edits its priority,
 * type and story points in place. A right click on a row or its menu button adds the task to the
 * active or the next sprint, or takes it out, after confirmation. The toolbar links to sprint
 * start or closing. After closing, the Backlog shows a notice linking to the sprint report.
 */
const router = useRouter();
const backlog = useApi();
const reposApi = useApi();
const sprintsApi = useApi();
const sprintRequests = useLatestRequest();
const refreshApi = useApi();

const items = ref<readonly BacklogItem[] | null>(null);
const warnings = ref<readonly BacklogWarning[]>([]);
const repos = ref<readonly FollowedRepository[]>([]);
/** Assignees seen in the backlog, so that filtering on one keeps the others as choices. */
const knownAssignees = ref(new Map<string, string>());
const notice = ref<{ text: string; link?: string; linkLabel?: string } | null>(null);
const actionError = shallowRef<ApiError | null>(null);
/** Why the latest backlog read failed. A stale request never sets it. */
const loadError = shallowRef<ApiError | null>(null);
const creating = ref(false);
const sprintList = shallowRef<SprintListBody | null>(null);
const sprintLoadError = shallowRef<ApiError | null>(null);
const activeSprint = computed(() =>
  sprintList.value?.sprints.find((sprint) => sprint.number === sprintList.value?.activeSprint),
);
const activeSprintName = computed(() => activeSprint.value?.name ?? null);
const sprintRepoWarnings = computed(() => sprintList.value?.repoWarnings ?? []);
const canStartSprint = computed(
  () => sprintList.value?.activeSprint === null && sprintRepoWarnings.value.length === 0,
);

const filters: WritableComputedRef<BacklogFilters> = useQueryState<BacklogFilters>({
  read: filtersFromQuery,
  write: (next): LocationQueryRaw => ({ ...filtersToQuery(next), ...sortToQuery(sort.value) }),
  onChange: () => void loadBacklog(),
});

const sort: WritableComputedRef<BacklogSort> = useQueryState<BacklogSort>({
  read: sortFromQuery,
  write: (next): LocationQueryRaw => ({ ...filtersToQuery(filters.value), ...sortToQuery(next) }),
});

/** Repository errors send the user to `/repositories`; other warnings are about tasks. */
const REPO_ERRORS = new Set(['repo-not-found', 'missing-rules', 'invalid-rules', 'unreachable']);
const repoErrors = computed(() => warnings.value.filter((w) => REPO_ERRORS.has(w.code)));
const otherWarnings = computed(() => warnings.value.filter((w) => !REPO_ERRORS.has(w.code)));

const okRepos = computed(() => repos.value.filter((item) => item.rules.status === 'ok'));
const typesOfRepos = computed(() => typesByRepo(okRepos.value));
const names = computed(() => repoNames(repos.value));

const groups = computed(() => backlogFilterGroups(repos.value, knownAssignees.value));

let latest = 0;

async function loadBacklog(): Promise<void> {
  const request = ++latest;
  const query = {
    ...(filtersToQuery(filters.value) as Record<string, string[]>),
    ...(sort.value === DEFAULT_SORT ? {} : { sort: sort.value }),
  };
  let body;
  try {
    body = await backlog.send((api) => api.api.backlog.$get({ query }));
  } catch (error) {
    if (request === latest) loadError.value = ApiError.from(error);
    return;
  }
  // A newer request (filters or sort changed meanwhile) wins.
  if (request !== latest) return;
  loadError.value = null;
  items.value = body.items;
  warnings.value = body.warnings;
  knownAssignees.value = withAssignees(knownAssignees.value, body.items);
}

async function loadRepos(): Promise<void> {
  const body = await reposApi.call((api) => api.api.repos.$get());
  if (body !== undefined) repos.value = body.repos;
}

/** Reads the backlog, repositories and active sprint again after clearing the server cache. */
async function refreshBacklog(): Promise<void> {
  const done = await refreshApi.call((api) => api.api.refresh.$post());
  if (done === undefined) {
    actionError.value = refreshApi.error.value;
    return;
  }
  await Promise.all([loadRepos(), loadBacklog(), loadSprints()]);
}

async function loadSprints(): Promise<void> {
  const isCurrent = sprintRequests.begin();
  try {
    const body = await sprintsApi.send((api) => api.api.sprints.$get({ query: {} }));
    if (!isCurrent()) return;
    sprintList.value = body;
    sprintLoadError.value = null;
  } catch (error) {
    if (!isCurrent()) return;
    sprintList.value = null;
    sprintLoadError.value = ApiError.from(error);
  }
}

onMounted(() => {
  const closed = takeClosedSprint(router.options.history);
  if (closed !== null) {
    notice.value = {
      text: `${closed.title} closed.`,
      link: `/reports/${String(closed.number)}/report`,
      linkLabel: 'Open its report',
    };
  }
  void loadRepos();
  void loadSprints();
  void loadBacklog();
});

/** A row wrote a field: its check mark tells it, the backlog is read again for the new order. */
function onUpdated(): void {
  actionError.value = null;
  void loadBacklog();
}

function onFailed(error: ApiError): void {
  notice.value = null;
  actionError.value = error;
}

let noticeTimer: ReturnType<typeof setTimeout> | undefined;
onBeforeUnmount(() => clearTimeout(noticeTimer));

/**
 * Reads the backlog again: the server lists the new task at its place even when the forge does
 * not list it yet.
 */
async function onCreated(task: BacklogItem): Promise<void> {
  creating.value = false;
  actionError.value = null;
  notice.value = { text: `Task created: ${task.ref}.`, link: taskRoute(task.ref) };
  clearTimeout(noticeTimer);
  noticeTimer = setTimeout(() => (notice.value = null), 2000);
  await loadBacklog();
}

/** The task whose sprint menu is open, and where. */
const menu = shallowRef<{
  item: BacklogItem;
  position: { x: number; y: number };
  opener: HTMLElement | null;
} | null>(null);

/** A sprint change went through: say so and read the backlog again. */
async function onSprintChanged(message: string): Promise<void> {
  actionError.value = null;
  notice.value = { text: message };
  clearTimeout(noticeTimer);
  noticeTimer = setTimeout(() => (notice.value = null), 3000);
  await loadBacklog();
}

function clearFilters(): void {
  filters.value = filtersFromQuery({});
}
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="view-backlog">
    <div class="flex flex-wrap items-center gap-2">
      <AppButton
        variant="primary"
        icon="plus"
        :disabled="okRepos.length === 0"
        data-testid="new-task-open"
        @click="creating = true"
      >
        New task
      </AppButton>
      <AppLinkButton
        v-if="canStartSprint"
        to="/sprints/start"
        icon="sprints"
        data-testid="start-sprint-link"
        >Start a sprint</AppLinkButton
      >
      <span
        v-else-if="activeSprint !== undefined"
        class="text-xs text-text-muted"
        data-testid="active-sprint"
        >{{ activeSprintName }} is active.</span
      >
      <AppLinkButton
        v-if="activeSprint !== undefined"
        to="/sprints/close?from=backlog"
        icon="lock"
        data-testid="close-sprint-link"
        >Close the sprint</AppLinkButton
      >
      <span class="flex-1" />
      <span v-if="items !== null" class="text-xs text-text-muted" data-testid="backlog-count">
        {{ items.length }} task{{ items.length === 1 ? '' : 's' }}
      </span>
      <AppButton
        variant="ghost"
        size="sm"
        icon="refresh"
        aria-label="Read the backlog again from the forge"
        title="Read the backlog again from the forge"
        :disabled="refreshApi.loading.value"
        :class="refreshApi.loading.value ? 'animate-pulse' : ''"
        data-testid="backlog-refresh"
        @click="refreshBacklog"
      />
    </div>

    <WarningList
      title="Some sprint milestones could not be read."
      :warnings="sprintRepoWarnings"
      data-testid="backlog-sprint-warnings"
    />
    <ErrorBanner
      v-if="sprintLoadError"
      :error="sprintLoadError"
      title="The sprints cannot be read."
      data-testid="backlog-sprint-error"
    />

    <div class="flex flex-wrap items-start gap-2">
      <BacklogFilterBar v-model="filters" :groups="groups" class="min-w-0 flex-[1_1_20rem]" />
      <label class="inline-flex items-center gap-1.5 text-xs font-semibold text-text-muted">
        Sort
        <select
          v-model="sort"
          class="min-h-7 rounded-control border border-border-strong bg-surface px-2 text-xs font-medium text-text"
          data-testid="backlog-sort"
        >
          <option v-for="choice in BACKLOG_SORTS" :key="choice.value" :value="choice.value">
            {{ choice.label }}
          </option>
        </select>
      </label>
    </div>

    <div
      v-if="repoErrors.length > 0"
      role="alert"
      class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="repo-warnings"
    >
      <AppIcon name="alert" class="mt-0.5" />
      <div class="flex min-w-0 flex-1 flex-col gap-1">
        <p class="m-0 font-semibold">
          {{
            repoErrors.length === 1
              ? 'One repository cannot be read: its tasks are missing.'
              : `${repoErrors.length} repositories cannot be read: their tasks are missing.`
          }}
        </p>
        <ul class="m-0 list-none p-0">
          <li
            v-for="warning in repoErrors"
            :key="`${repoKey(warning.repo)} ${warning.code}`"
            data-testid="repo-warning"
            :data-code="warning.code"
          >
            {{ warning.message }}
          </li>
        </ul>
        <RouterLink
          to="/repositories"
          class="font-semibold text-warning-text"
          data-testid="repo-warnings-link"
          >Open Repositories</RouterLink
        >
      </div>
    </div>
    <ul
      v-if="otherWarnings.length > 0"
      role="status"
      class="m-0 flex list-none flex-col gap-1 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
    >
      <li
        v-for="(warning, index) in otherWarnings"
        :key="index"
        data-testid="task-warning"
        :data-code="warning.code"
      >
        {{ warning.message }}
      </li>
    </ul>

    <p
      v-if="notice"
      role="status"
      class="m-0 rounded-control border border-border bg-success-soft px-3 py-2 text-[13px] text-success-text"
      data-testid="backlog-notice"
    >
      {{ notice.text }}
      <RouterLink v-if="notice.link" :to="notice.link" class="font-semibold text-success-text">{{
        notice.linkLabel ?? 'Open it'
      }}</RouterLink>
    </p>
    <ErrorBanner v-if="actionError" :error="actionError" title="The change was refused." />
    <ErrorBanner v-if="loadError" :error="loadError" title="The backlog cannot be read." />

    <p v-if="items === null && backlog.loading.value" class="m-0 text-[13px] text-text-muted">
      Loading…
    </p>
    <template v-else-if="items !== null && items.length === 0">
      <EmptyState
        v-if="hasFilters(filters)"
        title="No task matches the filters"
        icon="backlog"
        data-testid="backlog-empty"
      >
        <template #description>
          <p class="m-0">Change or clear the filters to see more tasks.</p>
        </template>
        <AppButton data-testid="backlog-empty-clear" @click="clearFilters">Clear filters</AppButton>
      </EmptyState>
      <EmptyState
        v-else-if="repos.length === 0"
        title="No repository followed"
        icon="projects"
        data-testid="backlog-empty"
      >
        <template #description>
          <p class="m-0">The backlog lists the open issues of the repositories KanbAI follows.</p>
        </template>
        <RouterLink to="/repositories" class="text-[13px] font-semibold text-accent-text"
          >Follow a repository</RouterLink
        >
      </EmptyState>
      <EmptyState v-else title="The backlog is empty" icon="backlog" data-testid="backlog-empty">
        <template #description>
          <p class="m-0">No open issue in the followed repositories.</p>
        </template>
      </EmptyState>
    </template>
    <ul
      v-else-if="items !== null"
      class="m-0 flex list-none flex-col gap-2 p-0"
      data-testid="backlog-list"
    >
      <BacklogRow
        v-for="item in items"
        :key="item.ref"
        :item="item"
        :types="typesOfRepos.get(repoKey(item.repo)) ?? []"
        :repo-name="names.get(repoKey(item.repo)) ?? null"
        :active-sprint-name="activeSprintName"
        :menu-open="menu?.item.ref === item.ref"
        @updated="onUpdated"
        @failed="onFailed"
        @menu="(position, opener) => (menu = { item, position, opener })"
      />
    </ul>

    <TaskSprintMenu
      :item="menu?.item ?? null"
      :position="menu?.position ?? null"
      :opener="menu?.opener ?? null"
      :active-sprint-name="activeSprintName"
      @close="menu = null"
      @done="onSprintChanged"
      @refused="loadBacklog"
    />

    <NewTaskDialog
      :open="creating"
      :repos="okRepos"
      @close="creating = false"
      @created="onCreated"
    />
  </div>
</template>
