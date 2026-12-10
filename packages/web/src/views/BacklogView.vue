<script setup lang="ts">
import {
  computed,
  onBeforeUnmount,
  onMounted,
  ref,
  shallowRef,
  watch,
  type WritableComputedRef,
} from 'vue';
import { onBeforeRouteUpdate, RouterLink, useRouter, type LocationQueryRaw } from 'vue-router';
import { ApiError } from '../api.js';
import BacklogFilterBar from '../components/backlog/BacklogFilterBar.vue';
import BacklogRow from '../components/backlog/BacklogRow.vue';
import NewTaskDialog from '../components/backlog/NewTaskDialog.vue';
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
import SprintSelectionPanel from '../components/sprint/SprintSelectionPanel.vue';
import SprintStartedNotice from '../components/sprint/SprintStartedNotice.vue';
import { sprintTitle } from '../components/sprint/sprint.js';
import { DROP_SELECTION_QUESTION, useSprintStart } from '../components/sprint/useSprintStart.js';
import AppDialog from '../components/ui/AppDialog.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';
import { useQueryState } from '../composables/useQueryState.js';

/**
 * `/backlog`: the open tasks of every followed repository, filtered and sorted (filters and sort
 * kept in the URL query), with task creation; each row opens its task and edits its priority, type
 * and story points in place. Without an active sprint, "Start a sprint" plans the next one here
 * (`?plan=1`): each row gets a checkbox, and the selected tasks, with their planned story points,
 * show in a panel beside the list (`useSprintStart`).
 */
const router = useRouter();
const backlog = useApi();
const reposApi = useApi();

const items = ref<readonly BacklogItem[] | null>(null);
const warnings = ref<readonly BacklogWarning[]>([]);
const repos = ref<readonly FollowedRepository[]>([]);
/** Assignees seen in the backlog, so that filtering on one keeps the others as choices. */
const knownAssignees = ref(new Map<string, string>());
const notice = ref<{ text: string; link?: string } | null>(null);
const actionError = shallowRef<ApiError | null>(null);
/** Why the latest backlog read failed. A stale request never sets it. */
const loadError = shallowRef<ApiError | null>(null);
const creating = ref(false);

const sprint = useSprintStart(
  items,
  () => planningAsked.value,
  async (started) => {
    // The sprint is on: its board is what the user wants to see next, once the warnings are read.
    if (started.warnings.length === 0) await router.push('/kanban');
    else planRequested.value = false;
  },
);
const { activeSprint, activeSprintName } = sprint;

/** The whole URL query of the screen: filters, sort and sprint planning. */
function queryOf(
  nextFilters: BacklogFilters,
  nextSort: BacklogSort,
  plan: boolean,
): LocationQueryRaw {
  return {
    ...filtersToQuery(nextFilters),
    ...sortToQuery(nextSort),
    ...(plan ? { plan: '1' } : {}),
  };
}

const filters: WritableComputedRef<BacklogFilters> = useQueryState<BacklogFilters>({
  read: filtersFromQuery,
  write: (next) => queryOf(next, sort.value, planRequested.value),
  onChange: () => void loadBacklog(),
});

const sort: WritableComputedRef<BacklogSort> = useQueryState<BacklogSort>({
  read: sortFromQuery,
  write: (next) => queryOf(filters.value, next, planRequested.value),
});

/** `?plan=1`: the next sprint is being planned. */
const planRequested: WritableComputedRef<boolean> = useQueryState<boolean>({
  read: (query) => query.plan === '1',
  write: (next) => queryOf(filters.value, sort.value, next),
});
/**
 * The planning is asked for and no sprint is known to be active: its selection is at stake,
 * even while the sprints are being read again (after Refresh or a reload).
 */
const planningAsked = computed(() => planRequested.value && typeof activeSprint.value !== 'number');
/** Planning applies only once the sprints are read and none is active. */
const planning = computed(() => planRequested.value && activeSprint.value === null);
watch(planning, (on) => on && void sprint.loadCapacity(), { immediate: true });
// Planning left any other way than Cancel (the Backlog link, the address): its selection goes.
watch(planRequested, (on) => {
  if (!on) sprint.clearSelection();
});
// Leaving the planning another way than Cancel (the Backlog link, Back) asks first, too.
onBeforeRouteUpdate((to) => {
  const leaving = to.query.plan !== '1' && planningAsked.value;
  if (leaving && sprint.selection.value.length > 0) return window.confirm(DROP_SELECTION_QUESTION);
  return true;
});

/** A read, the latest preview or a sprint start is on its way. */
const busy = computed(() => backlog.loading.value || reposApi.loading.value || sprint.busy.value);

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

onMounted(() => {
  void loadRepos();
  void sprint.loadSprints();
  void loadBacklog();
});

function startPlanning(): void {
  sprint.dismissStarted();
  planRequested.value = true;
}

/** Leaves the sprint planning, after asking when tasks are selected. */
function cancelPlanning(): void {
  if (sprint.selection.value.length > 0 && !window.confirm(DROP_SELECTION_QUESTION)) return;
  leavePlanning();
}

function leavePlanning(): void {
  sprint.clearSelection();
  planRequested.value = false;
}

/**
 * Planning was asked for while a sprint is active: opened that way, or a sprint was started
 * meanwhile (by someone else) and the start was refused. Says so, rather than closing the
 * planning silently.
 */
const planningRefused = computed(
  () =>
    planRequested.value && typeof activeSprint.value === 'number' && sprint.started.value === null,
);
const activeSprintTitle = computed(() =>
  typeof activeSprint.value === 'number'
    ? (activeSprintName.value ?? sprintTitle(activeSprint.value, sprint.sprintTeam.value))
    : '',
);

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

function clearFilters(): void {
  filters.value = filtersFromQuery({});
}
</script>

<template>
  <div class="flex flex-col gap-4" :aria-busy="busy" data-testid="view-backlog">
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
      <AppButton
        v-if="planning"
        variant="ghost"
        icon="close"
        :disabled="sprint.starting.value"
        data-testid="plan-sprint-cancel"
        @click="cancelPlanning"
      >
        Cancel planning
      </AppButton>
      <AppButton
        v-else-if="activeSprint === null"
        icon="sprints"
        data-testid="plan-sprint"
        @click="startPlanning"
      >
        Start a sprint
      </AppButton>
      <span
        v-else-if="activeSprint !== undefined"
        class="text-xs text-text-muted"
        data-testid="active-sprint"
        >{{ activeSprintTitle }} is active.</span
      >
      <span class="flex-1" />
      <span v-if="items !== null" class="text-xs text-text-muted" data-testid="backlog-count">
        {{ items.length }} task{{ items.length === 1 ? '' : 's' }}
      </span>
    </div>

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
      <RouterLink v-if="notice.link" :to="notice.link" class="font-semibold text-success-text"
        >Open it</RouterLink
      >
    </p>
    <ErrorBanner v-if="actionError" :error="actionError" title="The change was refused." />
    <ErrorBanner v-if="loadError" :error="loadError" title="The backlog cannot be read." />
    <ErrorBanner
      v-if="sprint.sprintsError.value"
      :error="sprint.sprintsError.value"
      title="The sprints cannot be read."
    />
    <SprintStartedNotice v-if="sprint.started.value" :started="sprint.started.value" />
    <div
      v-if="planningRefused"
      role="alert"
      class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      data-testid="planning-refused"
    >
      <AppIcon name="alert" class="mt-0.5" />
      <div class="flex min-w-0 flex-1 flex-col gap-1.5">
        <p class="m-0 font-semibold">
          {{ activeSprintTitle }} is active: no sprint can be started from this selection.
        </p>
        <p class="m-0">
          One sprint runs at a time. Close {{ activeSprintTitle }} before planning the next one;
          tasks can still be added to it from their page.
        </p>
        <p v-if="sprint.startError.value" class="m-0" data-testid="planning-refused-reason">
          {{ sprint.startError.value.message }}
        </p>
        <div class="flex flex-wrap items-center gap-3">
          <RouterLink
            to="/kanban"
            class="font-semibold text-warning-text"
            data-testid="planning-refused-kanban"
            >Open {{ activeSprintTitle }}</RouterLink
          >
          <RouterLink to="/sprints/close" class="text-warning-text">Close the sprint</RouterLink>
          <AppButton size="sm" data-testid="planning-refused-dismiss" @click="leavePlanning">
            Back to the backlog
          </AppButton>
        </div>
      </div>
    </div>
    <template v-if="planning">
      <ErrorBanner
        v-if="sprint.previewError.value"
        :error="sprint.previewError.value"
        title="The selection cannot be checked."
      />
      <div
        v-for="error in sprint.previewErrors.value"
        :key="error.code"
        role="alert"
        class="rounded-control border border-danger-border bg-danger-soft px-3 py-2 text-[13px] text-danger-text"
        data-testid="preview-error"
        :data-code="error.code"
      >
        {{ error.message }}
      </div>
      <div
        v-if="sprint.startError.value && sprint.confirming.value === null"
        class="flex flex-col gap-2"
      >
        <ErrorBanner :error="sprint.startError.value" title="The sprint was not started." />
        <div v-if="sprint.resumeSprint.value !== null">
          <AppButton
            variant="primary"
            :disabled="sprint.starting.value"
            data-testid="resume-start"
            @click="sprint.start(sprint.lastConfirmed.value)"
          >
            Finish starting {{ sprintTitle(sprint.resumeSprint.value, sprint.sprintTeam.value) }}
          </AppButton>
        </div>
      </div>
    </template>

    <div
      :class="
        planning
          ? 'grid grid-cols-[minmax(0,1fr)_360px] items-start gap-4 max-[1000px]:grid-cols-1'
          : 'flex flex-col'
      "
    >
      <section class="flex min-w-0 flex-col gap-2" aria-label="Backlog">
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
            <AppButton data-testid="backlog-empty-clear" @click="clearFilters"
              >Clear filters</AppButton
            >
          </EmptyState>
          <EmptyState
            v-else-if="repos.length === 0"
            title="No repository followed"
            icon="projects"
            data-testid="backlog-empty"
          >
            <template #description>
              <p class="m-0">
                The backlog lists the open issues of the repositories KanbAI follows.
              </p>
            </template>
            <RouterLink to="/repositories" class="text-[13px] font-semibold text-accent-text"
              >Follow a repository</RouterLink
            >
          </EmptyState>
          <EmptyState
            v-else
            title="The backlog is empty"
            icon="backlog"
            data-testid="backlog-empty"
          >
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
            :selection="
              planning
                ? {
                    selected: sprint.selectedRefs.value.has(item.ref),
                    blockers: sprint.blockersByRef.value.get(item.ref) ?? [],
                  }
                : undefined
            "
            @updated="onUpdated"
            @failed="onFailed"
            @toggle="sprint.toggle(item, $event)"
          />
        </ul>
      </section>

      <SprintSelectionPanel
        v-if="planning"
        class="sticky top-4 max-[1000px]:static"
        :sprint="sprint.preview.value?.sprint ?? null"
        :team="sprint.preview.value?.team ?? null"
        :entries="sprint.entries.value"
        :total-planned-sp="sprint.totalPlannedSp.value"
        :capacity="sprint.capacity.value"
        :warnings="sprint.checking.value ? [] : (sprint.preview.value?.warnings ?? [])"
        :checking="sprint.checking.value"
        :can-start="sprint.canStart.value"
        :starting="sprint.starting.value"
        @planned="sprint.setPlanned"
        @remove="sprint.remove"
        @start="sprint.requestStart"
      />
    </div>

    <NewTaskDialog
      :open="creating"
      :repos="okRepos"
      @close="creating = false"
      @created="onCreated"
    />

    <AppDialog
      :open="sprint.confirming.value !== null"
      :title="`Start ${sprint.preview.value ? sprintTitle(sprint.preview.value.sprint, sprint.preview.value.team) : 'the sprint'} anyway?`"
      :dismissible="!sprint.starting.value"
      @close="sprint.closeConfirm"
    >
      <p class="m-0 text-[13px] text-text-secondary">
        The selection needs a confirmation before the sprint starts:
      </p>
      <ul class="m-0 flex flex-col gap-1.5 pl-5 text-[13px]" data-testid="confirm-warnings">
        <li
          v-for="warning in sprint.confirming.value ?? []"
          :key="warning.code"
          data-testid="confirm-warning"
          :data-code="warning.code"
        >
          {{ warning.message }}
          <template v-if="sprint.warningTasks(warning).length > 0">
            ({{ sprint.warningTasks(warning).join(', ') }})</template
          >
        </li>
      </ul>
      <ErrorBanner v-if="sprint.startError.value" :error="sprint.startError.value" />
      <template #actions>
        <AppButton
          :disabled="sprint.starting.value"
          data-testid="confirm-start-cancel"
          @click="sprint.closeConfirm"
          >Cancel</AppButton
        >
        <AppButton
          variant="primary"
          :disabled="sprint.starting.value"
          data-testid="confirm-start"
          @click="sprint.start(sprint.confirming.value ?? [])"
          >Start the sprint</AppButton
        >
      </template>
    </AppDialog>
  </div>
</template>
