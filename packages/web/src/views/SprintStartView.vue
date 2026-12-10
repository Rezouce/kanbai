<script setup lang="ts">
import { computed, onMounted, ref, shallowRef } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { z } from 'zod';
import { ApiError } from '../api.js';
import BacklogFilterBar from '../components/backlog/BacklogFilterBar.vue';
import {
  backlogFilterGroups,
  filtersFromQuery,
  filtersToQuery,
  hasFilters,
  repoKey,
  repoNames,
  withAssignees,
  type BacklogFilters,
  type BacklogItem,
  type BacklogWarning,
} from '../components/backlog/backlog.js';
import type { FollowedRepository } from '../components/repositories/repositories.js';
import SprintCandidateRow from '../components/sprint/SprintCandidateRow.vue';
import SprintSelectionPanel, {
  type SelectionEntry,
} from '../components/sprint/SprintSelectionPanel.vue';
import {
  parsePlanned,
  sameTask,
  selectionBlockers,
  sprintTitle,
  startWarningsOf,
  taskBody,
  type CapacityHistory,
  type StartedSprint,
  type StartPreview,
  type StartWarning,
} from '../components/sprint/sprint.js';
import AppButton from '../components/ui/AppButton.vue';
import AppIcon from '../components/ui/AppIcon.vue';
import AppDialog from '../components/ui/AppDialog.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';
import { useLatestRequest } from '../composables/useLatestRequest.js';
import { useQueryState } from '../composables/useQueryState.js';
import { useUnsavedChanges } from '../composables/useUnsavedChanges.js';

/**
 * `/sprints/start`: the backlog with its filters (kept in the URL query), a checkbox on each task
 * that can be selected, and the selected tasks with their planned story points. Every change asks
 * `POST /api/sprints/preview`, whose violations, total, capacity and warnings are shown as they
 * come. Start asks to confirm the warnings, then `POST /api/sprints` sends the confirmations.
 * While a sprint is active, the screen refuses and links to it. The tasks queued for the next sprint
 * (`next-sprint` label) that can be selected are selected when the screen opens.
 */
const router = useRouter();
const backlog = useApi();
const reposApi = useApi();
const sprintsApi = useApi();
const capacityApi = useApi();
const previewApi = useApi();
const startApi = useApi();

/** Delay between the last keystroke in a planned SP field and the preview. */
const TYPING_DELAY = 300;

const items = ref<readonly BacklogItem[] | null>(null);
const warnings = ref<readonly BacklogWarning[]>([]);
const repos = ref<readonly FollowedRepository[]>([]);
const knownAssignees = ref(new Map<string, string>());
const loadError = shallowRef<ApiError | null>(null);
/** The active sprint, null when none, undefined until `GET /api/sprints` answered. */
const activeSprint = ref<number | null | undefined>(undefined);
/** Team of the sprints of the user, as the server read it; null without team. */
const sprintTeam = ref<string | null>(null);
const capacity = shallowRef<CapacityHistory | null>(null);

/** Selected tasks, in the order they were selected, with their planned SP as typed. */
const selection = ref<{ item: BacklogItem; planned: string }[]>([]);
const preview = shallowRef<StartPreview | null>(null);
/** The selection the screen opened with (the queued tasks), as `selectionKey` writes it. */
const preselection = ref<string | null>(null);
const selectionKey = (entries: readonly { item: BacklogItem; planned: string }[]): string =>
  JSON.stringify(entries.map((entry) => [entry.item.ref, entry.planned]));
/** A selection changed and not started yet: leaving the screen or Refresh asks first. */
useUnsavedChanges(
  () => selection.value.length > 0 && selectionKey(selection.value) !== preselection.value,
);
/** A preview is scheduled or on its way: what is shown may not match the selection. */
const checking = ref(false);
const startError = shallowRef<ApiError | null>(null);
/** Warnings the user is asked to confirm; null when the dialog is closed. */
const confirming = shallowRef<readonly StartWarning[] | null>(null);
/**
 * Sprint number to give as `resume`, in previews and starts, after a start that stopped half way.
 * Kept until a start succeeds: the server accepts it with another selection.
 */
const resumeSprint = ref<number | null>(null);
/** Warnings confirmed by the latest start request. */
const lastConfirmed = shallowRef<readonly StartWarning[]>([]);
/** Why the latest preview failed. An older request never sets it. */
const previewError = shallowRef<ApiError | null>(null);
const started = shallowRef<StartedSprint | null>(null);
const startedTaskRepoCount = computed(
  () => started.value?.repos.filter((entry) => entry.selected.length > 0).length ?? 0,
);

const filters = useQueryState<BacklogFilters>({
  read: filtersFromQuery,
  write: filtersToQuery,
  onChange: () => void loadBacklog(),
});
const groups = computed(() => backlogFilterGroups(repos.value, knownAssignees.value));

const blockersByRef = computed(
  () => new Map((items.value ?? []).map((item) => [item.ref, selectionBlockers(item)])),
);

const selectedRefs = computed(() => new Set(selection.value.map((entry) => entry.item.ref)));

const entries = computed<SelectionEntry[]>(() =>
  selection.value.map(({ item, planned }) => {
    const local = parsePlanned(planned) === undefined ? ['Enter a number of story points.'] : [];
    const check = preview.value?.selections.find((candidate) => sameTask(candidate.ref, item));
    return {
      item,
      planned,
      violations: [...local, ...(check?.violations.map((violation) => violation.message) ?? [])],
    };
  }),
);

const hasLocalErrors = computed(() =>
  selection.value.some((entry) => parsePlanned(entry.planned) === undefined),
);

const totalPlannedSp = computed(() => {
  if (preview.value !== null && !checking.value && !hasLocalErrors.value) {
    return preview.value.totalPlannedSp;
  }
  const sum = selection.value.reduce(
    (total, entry) => total + (parsePlanned(entry.planned) ?? 0),
    0,
  );
  return Math.round(sum * 1e6) / 1e6;
});

const canStart = computed(
  () =>
    selection.value.length > 0 &&
    !hasLocalErrors.value &&
    !checking.value &&
    preview.value?.canStart === true,
);

/** Errors of the preview that prevent any start, other than an active sprint (shown apart). */
const previewErrors = computed(
  () => preview.value?.errors.filter((error) => error.code !== 'active-sprint-exists') ?? [],
);

/** A read, the latest preview or a start is on its way. */
const busy = computed(
  () =>
    checking.value ||
    startApi.loading.value ||
    backlog.loading.value ||
    sprintsApi.loading.value ||
    reposApi.loading.value ||
    capacityApi.loading.value,
);

// ---------------------------------------------------------------------------------------------
// Reads

const backlogRequests = useLatestRequest();

async function loadBacklog(): Promise<void> {
  const isLatest = backlogRequests.begin();
  const query = filtersToQuery(filters.value) as Record<string, string[]>;
  let body;
  try {
    body = await backlog.send((api) => api.api.backlog.$get({ query }));
  } catch (error) {
    if (isLatest()) loadError.value = ApiError.from(error);
    return;
  }
  if (!isLatest()) return;
  loadError.value = null;
  items.value = body.items;
  warnings.value = body.warnings;
  knownAssignees.value = withAssignees(knownAssignees.value, body.items);
  preselect(body.items);
}

/**
 * Once, on the first read of the backlog: selects the tasks queued for the next sprint that can
 * be selected, with their estimate as planned SP.
 */
function preselect(found: readonly BacklogItem[]): void {
  if (preselection.value !== null) return;
  const queued = found.filter(
    (item) =>
      item.nextSprint && !selectedRefs.value.has(item.ref) && selectionBlockers(item).length === 0,
  );
  selection.value = [
    ...selection.value,
    ...queued.map((item) => ({ item, planned: plannedFor(item) })),
  ];
  preselection.value = selectionKey(selection.value);
  if (queued.length > 0) schedulePreview();
}

async function loadSprints(): Promise<void> {
  const body = await sprintsApi.call((api) => api.api.sprints.$get({ query: {} }));
  if (body !== undefined) {
    const active = body.sprints.find((sprint) => sprint.number === body.activeSprint) ?? null;
    activeSprint.value = active?.number ?? null;
    if (active !== null) sprintTeam.value = active.team;
  }
}

async function loadRepos(): Promise<void> {
  const body = await reposApi.call((api) => api.api.repos.$get());
  if (body !== undefined) repos.value = body.repos;
}

async function loadCapacity(): Promise<void> {
  const body = await capacityApi.call((api) => api.api.capacity.$get());
  if (body !== undefined && capacity.value === null) capacity.value = body;
}

onMounted(() => {
  void loadSprints();
  void loadRepos();
  void loadCapacity();
  void loadBacklog();
});

// ---------------------------------------------------------------------------------------------
// Preview

const previewRequests = useLatestRequest();

function selectionsBody() {
  return selection.value.map(({ item, planned }) => ({
    ...taskBody(item),
    plannedSp: parsePlanned(planned) ?? null,
  }));
}

async function runPreview(): Promise<void> {
  const isLatest = previewRequests.begin();
  if (selection.value.length === 0 || hasLocalErrors.value) {
    // Nothing to check, or a value the server cannot take: an older answer no longer applies.
    preview.value = null;
    previewError.value = null;
    checking.value = false;
    return;
  }
  checking.value = true;
  const resume = resumeSprint.value;
  let body;
  try {
    body = await previewApi.send((api) =>
      api.api.sprints.preview.$post({
        json: { selections: selectionsBody(), ...(resume === null ? {} : { resume }) },
      }),
    );
  } catch (failure) {
    if (!isLatest()) return;
    checking.value = false;
    // Nothing can start on an unchecked selection.
    preview.value = null;
    previewError.value = ApiError.from(failure);
    return;
  }
  // A newer change wins.
  if (!isLatest()) return;
  checking.value = false;
  previewError.value = null;
  if (resume !== null && body.errors.some((error) => error.code === 'resume-mismatch')) {
    // The half-done start no longer applies (closed, or another sprint started): drop it.
    forgetResume();
    return;
  }
  preview.value = body;
  sprintTeam.value = body.team;
  capacity.value = body.capacity;
  const active = body.errors.find((error) => error.code === 'active-sprint-exists');
  if (active !== undefined) activeSprint.value = active.sprint;
}

/** Stops continuing a half-done start, reads the sprints again and checks the selection anew. */
function forgetResume(): void {
  resumeSprint.value = null;
  if (startError.value?.code === 'sprint-start-incomplete') startError.value = null;
  void loadSprints();
  schedulePreview();
}

/** Asks the server again, at once or after the typing delay. */
function schedulePreview(delay = 0): void {
  checking.value = true;
  // Invalidates an answer on its way.
  previewRequests.invalidate();
  previewRequests.schedule(() => void runPreview(), delay);
}

/** The planned SP field of a task when it is selected: its estimate. */
function plannedFor(item: BacklogItem): string {
  return item.estimate === null ? '' : String(item.estimate);
}

function toggle(item: BacklogItem, on: boolean): void {
  if (on) {
    if (selectedRefs.value.has(item.ref)) return;
    selection.value = [...selection.value, { item, planned: plannedFor(item) }];
  } else {
    selection.value = selection.value.filter((entry) => entry.item.ref !== item.ref);
  }
  schedulePreview();
}

function remove(ref: string): void {
  selection.value = selection.value.filter((entry) => entry.item.ref !== ref);
  schedulePreview();
}

function setPlanned(ref: string, text: string): void {
  selection.value = selection.value.map((entry) =>
    entry.item.ref === ref ? { ...entry, planned: text } : entry,
  );
  schedulePreview(TYPING_DELAY);
}

// ---------------------------------------------------------------------------------------------
// Start

const incompleteSchema = z.object({ sprint: z.number() }).loose();

function onStart(): void {
  const current = preview.value?.warnings ?? [];
  if (current.length > 0) {
    startError.value = null;
    confirming.value = current;
  } else {
    void start([]);
  }
}

async function start(confirmed: readonly StartWarning[]): Promise<void> {
  const confirmations = [...new Set(confirmed.map((warning) => warning.code))];
  const resume = resumeSprint.value;
  lastConfirmed.value = confirmed;
  startError.value = null;
  let body;
  try {
    body = await startApi.send((api) =>
      api.api.sprints.$post({
        json: {
          selections: selectionsBody(),
          ...(confirmations.length > 0 ? { confirmations } : {}),
          ...(resume === null ? {} : { resume }),
        },
      }),
    );
  } catch (failure) {
    onStartFailed(ApiError.from(failure));
    return;
  }
  confirming.value = null;
  resumeSprint.value = null;
  lastConfirmed.value = [];
  started.value = body;
  sprintTeam.value = body.team;
  activeSprint.value = body.sprint;
  selection.value = [];
  preview.value = null;
  // The sprint is on: its board is what the user wants to see next, once the warnings are read.
  if (body.warnings.length === 0) await router.push('/kanban');
}

function onStartFailed(error: ApiError): void {
  if (error.code === 'confirmation-required') {
    // The warnings changed since the preview. The server names the ones not confirmed: ask
    // for them with the ones already confirmed, which must be sent again.
    const named = startWarningsOf(error.details);
    if (named !== null) {
      const codes = new Set(named.map((warning) => warning.code));
      confirming.value = [
        ...lastConfirmed.value.filter((warning) => !codes.has(warning.code)),
        ...named,
      ];
      startError.value = error;
      return;
    }
  }
  confirming.value = null;
  startError.value = error;
  if (error.code === 'sprint-start-incomplete') {
    const details = incompleteSchema.safeParse(error.details);
    resumeSprint.value = details.success ? details.data.sprint : null;
  } else if (error.code === 'active-sprint-exists' || error.code === 'sprint-started-meanwhile') {
    void loadSprints();
  } else if (error.code === 'resume-mismatch') {
    forgetResume();
  } else {
    schedulePreview();
  }
}

function warningTasks(warning: StartWarning): string[] {
  if (warning.code !== 'tasks-without-story-points') return [];
  return warning.tasks.map((task) => {
    const found = selection.value.find((entry) => sameTask(task, entry.item));
    return found === undefined ? `${task.repo.path}#${String(task.number)}` : found.item.ref;
  });
}

function clearFilters(): void {
  filters.value = filtersFromQuery({});
}
</script>

<template>
  <div class="flex flex-col gap-4" :aria-busy="busy" data-testid="view-sprint-start">
    <ErrorBanner
      v-if="sprintsApi.error.value"
      :error="sprintsApi.error.value"
      title="The sprints cannot be read."
    />

    <section
      v-if="started"
      class="flex flex-col gap-2 rounded-card border border-border bg-success-soft p-4 text-[13px] text-success-text"
      role="status"
      data-testid="sprint-started"
    >
      <h2 class="m-0 text-base font-semibold">
        {{ sprintTitle(started.sprint, started.team) }} started
      </h2>
      <p class="m-0">
        {{ started.totalPlannedSp }} SP planned, in {{ startedTaskRepoCount }}
        {{ startedTaskRepoCount === 1 ? 'repository' : 'repositories' }}.
      </p>
      <ul class="m-0 pl-5">
        <li v-for="entry in started.repos" :key="repoKey(entry.repo)">
          <template v-if="entry.selected.length > 0">
            {{ repoKey(entry.repo) }}: {{ entry.assigned.length }} task{{
              entry.assigned.length === 1 ? '' : 's'
            }}
            attached{{ entry.milestoneCreated ? ', milestone created' : '' }}
          </template>
          <template v-else-if="entry.milestoneCreated">
            {{ repoKey(entry.repo) }}: milestone created
          </template>
          <template v-else-if="!entry.complete">
            {{ repoKey(entry.repo) }}: milestone not created
          </template>
          <template v-else>{{ repoKey(entry.repo) }}: already up to date</template>
        </li>
      </ul>
      <ul
        v-if="started.warnings.length > 0"
        class="m-0 flex list-none flex-col gap-1 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
        data-testid="sprint-started-warnings"
      >
        <li
          v-for="(warning, index) in started.warnings"
          :key="index"
          class="flex items-start gap-2"
          :data-code="warning.code"
        >
          <AppIcon name="alert" class="mt-0.5 shrink-0" />{{ warning.message }}
        </li>
      </ul>
      <RouterLink
        to="/kanban"
        class="font-semibold text-success-text"
        data-testid="sprint-started-link"
        >Open the Kanban</RouterLink
      >
    </section>

    <EmptyState
      v-else-if="activeSprint !== null && activeSprint !== undefined"
      :title="`${sprintTitle(activeSprint, sprintTeam)} is active`"
      icon="sprints"
      data-testid="active-sprint-refusal"
    >
      <template #description>
        <p class="m-0">
          One sprint runs at a time. Close {{ sprintTitle(activeSprint, sprintTeam) }} before
          starting the next one. Tasks can still be added to it from the backlog.
        </p>
      </template>
      <RouterLink
        to="/kanban"
        class="text-[13px] font-semibold text-accent-text"
        data-testid="active-sprint-link"
        >Open {{ sprintTitle(activeSprint, sprintTeam) }}</RouterLink
      >
      <RouterLink to="/sprints/close" class="text-[13px] text-accent-text"
        >Close the sprint</RouterLink
      >
    </EmptyState>

    <template v-else-if="activeSprint === null">
      <BacklogFilterBar v-model="filters" :groups="groups" />

      <ul
        v-if="warnings.length > 0"
        role="status"
        class="m-0 flex list-none flex-col gap-1 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      >
        <li
          v-for="(warning, index) in warnings"
          :key="index"
          data-testid="backlog-warning"
          :data-code="warning.code"
        >
          {{ warning.message }}
        </li>
      </ul>
      <ErrorBanner v-if="loadError" :error="loadError" title="The backlog cannot be read." />
      <ErrorBanner
        v-if="previewError"
        :error="previewError"
        title="The selection cannot be checked."
      />
      <div
        v-for="error in previewErrors"
        :key="error.code"
        role="alert"
        class="rounded-control border border-danger-border bg-danger-soft px-3 py-2 text-[13px] text-danger-text"
        data-testid="preview-error"
        :data-code="error.code"
      >
        {{ error.message }}
      </div>
      <div v-if="startError && confirming === null" class="flex flex-col gap-2">
        <ErrorBanner :error="startError" title="The sprint was not started." />
        <div v-if="resumeSprint !== null">
          <AppButton
            variant="primary"
            :disabled="startApi.loading.value"
            data-testid="resume-start"
            @click="start(lastConfirmed)"
          >
            Finish starting {{ sprintTitle(resumeSprint, sprintTeam) }}
          </AppButton>
        </div>
      </div>

      <div class="grid grid-cols-[minmax(0,1fr)_360px] items-start gap-4 max-[1000px]:grid-cols-1">
        <section class="flex min-w-0 flex-col gap-2" aria-label="Backlog">
          <p v-if="items === null && backlog.loading.value" class="m-0 text-[13px] text-text-muted">
            Loading…
          </p>
          <EmptyState
            v-else-if="items !== null && items.length === 0"
            :title="hasFilters(filters) ? 'No task matches the filters' : 'The backlog is empty'"
            icon="backlog"
            data-testid="candidates-empty"
          >
            <AppButton v-if="hasFilters(filters)" @click="clearFilters">Clear filters</AppButton>
          </EmptyState>
          <ul
            v-else-if="items !== null"
            class="m-0 flex list-none flex-col gap-1.5 p-0"
            data-testid="candidates"
          >
            <SprintCandidateRow
              v-for="item in items"
              :key="item.ref"
              :item="item"
              :repo-name="repoNames(repos).get(repoKey(item.repo)) ?? null"
              :selected="selectedRefs.has(item.ref)"
              :blockers="blockersByRef.get(item.ref) ?? []"
              @toggle="toggle(item, $event)"
            />
          </ul>
        </section>

        <SprintSelectionPanel
          class="sticky top-4 max-[1000px]:static"
          :sprint="preview?.sprint ?? null"
          :team="preview?.team ?? null"
          :entries="entries"
          :total-planned-sp="totalPlannedSp"
          :capacity="capacity"
          :warnings="checking ? [] : (preview?.warnings ?? [])"
          :checking="checking"
          :can-start="canStart"
          :starting="startApi.loading.value"
          @planned="setPlanned"
          @remove="remove"
          @start="onStart"
        />
      </div>
    </template>

    <AppDialog
      :open="confirming !== null"
      :title="`Start ${preview ? sprintTitle(preview.sprint, preview.team) : 'the sprint'} anyway?`"
      :dismissible="!startApi.loading.value"
      @close="confirming = null"
    >
      <p class="m-0 text-[13px] text-text-secondary">
        The selection needs a confirmation before the sprint starts:
      </p>
      <ul class="m-0 flex flex-col gap-1.5 pl-5 text-[13px]" data-testid="confirm-warnings">
        <li
          v-for="warning in confirming ?? []"
          :key="warning.code"
          data-testid="confirm-warning"
          :data-code="warning.code"
        >
          {{ warning.message }}
          <template v-if="warningTasks(warning).length > 0">
            ({{ warningTasks(warning).join(', ') }})</template
          >
        </li>
      </ul>
      <ErrorBanner v-if="startError" :error="startError" />
      <template #actions>
        <AppButton
          :disabled="startApi.loading.value"
          data-testid="confirm-start-cancel"
          @click="confirming = null"
          >Cancel</AppButton
        >
        <AppButton
          variant="primary"
          :disabled="startApi.loading.value"
          data-testid="confirm-start"
          @click="start(confirming ?? [])"
          >Start the sprint</AppButton
        >
      </template>
    </AppDialog>
  </div>
</template>
