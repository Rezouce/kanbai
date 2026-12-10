import { computed, ref, shallowRef, watch, type Ref } from 'vue';
import { z } from 'zod';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import { useLatestRequest } from '../../composables/useLatestRequest.js';
import { useKeptState } from '../../composables/useKeptState.js';
import { useUnsavedChanges } from '../../composables/useUnsavedChanges.js';
import type { BacklogItem } from '../backlog/backlog.js';
import type { SelectionEntry } from './SprintSelectionPanel.vue';
import {
  parsePlanned,
  sameTask,
  selectionBlockers,
  startWarningsOf,
  taskBody,
  type CapacityHistory,
  type StartedSprint,
  type StartPreview,
  type StartWarning,
} from './sprint.js';

/** Delay between the last keystroke in a planned SP field and the preview. */
const TYPING_DELAY = 300;

/** Question asked before Cancel planning drops the selected tasks. */
export const DROP_SELECTION_QUESTION = 'Drop the selected tasks? The sprint has not been started.';

const incompleteSchema = z.object({ sprint: z.number() }).loose();

type SelectionItem = { item: BacklogItem; planned: string };

/**
 * A selection saved in the tab, read back after a reload. The tasks are the backlog's, saved by
 * this screen; each one takes the values of the next backlog read.
 */
const keptSelectionSchema = z.array(
  z.object({
    item: z
      .object({
        ref: z.string(),
        repo: z.object({ host: z.string(), path: z.string() }).loose(),
        number: z.number(),
        title: z.string(),
        estimate: z.number().nullable(),
      })
      .loose(),
    planned: z.string(),
  }),
);

function readSelection(saved: unknown): SelectionItem[] | undefined {
  const parsed = keptSelectionSchema.safeParse(saved);
  return parsed.success ? (parsed.data as unknown as SelectionItem[]) : undefined;
}

/** Warnings confirmed before a reload, sent again to finish a start. */
function readWarnings(saved: unknown): StartWarning[] | undefined {
  const parsed = z.array(z.object({ code: z.string() }).loose()).safeParse(saved);
  return parsed.success ? (parsed.data as unknown as StartWarning[]) : undefined;
}

/**
 * The sprint start, planned from the backlog: the active sprint, the selected tasks with their
 * planned story points, and the previews and the start. Every change asks
 * `POST /api/sprints/preview`, whose violations, total, capacity and warnings are kept as they
 * come. Start asks to confirm the warnings, then `POST /api/sprints` sends the confirmations.
 * `items` are the backlog tasks shown, to tell which ones can be selected; `planning` says
 * whether the planning is asked for (a selection counts as unsaved only then); `onStarted` is
 * called once a sprint started. The state is returned read-only, changed through the actions.
 */
export function useSprintStart(
  items: Ref<readonly BacklogItem[] | null>,
  planning: () => boolean,
  onStarted: (sprint: StartedSprint) => void | Promise<void>,
) {
  const sprintsApi = useApi();
  const capacityApi = useApi();
  const previewApi = useApi();
  const startApi = useApi();

  /** Number of the active sprint, null when none; undefined until `GET /api/sprints` answered. */
  const activeSprint = ref<number | null | undefined>(undefined);
  /** Name of the active sprint (`Sprint 4 · api`), as the server gives it. */
  const activeSprintName = ref<string | null>(null);
  /** Team of the sprints of the user, as the server read it; null without team. */
  const sprintTeam = ref<string | null>(null);
  const capacity = shallowRef<CapacityHistory | null>(null);

  /**
   * Selected tasks, in the order they were selected, with their planned SP as typed. Refresh
   * keeps them (`useKeptState`); the tasks are then read again from the backlog.
   */
  const selection = useKeptState<SelectionItem[]>(
    'sprint-start:selection',
    () => [],
    readSelection,
  );
  const preview = shallowRef<StartPreview | null>(null);
  useUnsavedChanges(() => planning() && selection.value.length > 0, {
    keptOnRefresh: true,
    question: DROP_SELECTION_QUESTION,
  });
  /** A preview is scheduled or on its way: what is shown may not match the selection. */
  const checking = ref(false);
  const startError = shallowRef<ApiError | null>(null);
  /** Warnings the user is asked to confirm; null when the dialog is closed. */
  const confirming = shallowRef<readonly StartWarning[] | null>(null);
  /**
   * Sprint number to give as `resume`, in previews and starts, after a start that stopped half
   * way. Kept until a start succeeds: the server accepts it with another selection.
   */
  const resumeSprint = useKeptState<number | null>(
    'sprint-start:resume',
    () => null,
    (saved) => {
      const parsed = z.number().nullable().safeParse(saved);
      return parsed.success ? parsed.data : undefined;
    },
  );
  /** Warnings confirmed by the latest start request. */
  const lastConfirmed = useKeptState<readonly StartWarning[]>(
    'sprint-start:confirmed',
    () => [],
    readWarnings,
  );
  /** Why the latest preview failed. An older request never sets it. */
  const previewError = shallowRef<ApiError | null>(null);
  const started = shallowRef<StartedSprint | null>(null);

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

  /** A sprint read, the capacity, the latest preview or a start is on its way. */
  const busy = computed(
    () =>
      checking.value ||
      startApi.loading.value ||
      sprintsApi.loading.value ||
      capacityApi.loading.value,
  );

  // -------------------------------------------------------------------------------------------
  // Reads

  async function loadSprints(): Promise<void> {
    const body = await sprintsApi.call((api) => api.api.sprints.$get({ query: {} }));
    if (body !== undefined) {
      const active = body.sprints.find((sprint) => sprint.number === body.activeSprint) ?? null;
      activeSprint.value = active?.number ?? null;
      activeSprintName.value = active?.name ?? null;
      if (active !== null) sprintTeam.value = active.team;
    }
  }

  /** Reads the capacity history once, for the selection panel. */
  async function loadCapacity(): Promise<void> {
    if (capacity.value !== null || capacityApi.loading.value) return;
    const body = await capacityApi.call((api) => api.api.capacity.$get());
    if (body !== undefined && capacity.value === null) capacity.value = body;
  }

  // -------------------------------------------------------------------------------------------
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
    if (active !== undefined) {
      // A sprint started meanwhile: nothing can be planned any more.
      activeSprint.value = active.sprint;
      activeSprintName.value = null;
    }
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

  function toggle(item: BacklogItem, on: boolean): void {
    if (on) {
      if (selectedRefs.value.has(item.ref)) return;
      selection.value = [...selection.value, { item, planned: plannedOf(item.estimate) }];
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

  /** Drops the selection and what was checked about it (planning cancelled). */
  function clearSelection(): void {
    previewRequests.invalidate();
    selection.value = [];
    preview.value = null;
    previewError.value = null;
    checking.value = false;
    confirming.value = null;
    if (resumeSprint.value === null) startError.value = null;
  }

  /** The planned SP field prefilled with an estimate. */
  function plannedOf(estimate: number | null): string {
    return estimate === null ? '' : String(estimate);
  }

  /**
   * The backlog was read again (a row edited, Refresh, other filters): the selected tasks take
   * their new values, a new estimate becoming the planned SP, and the selection is checked
   * again, since Ready or the estimate may have changed. A task the backlog no longer shows keeps
   * its last values.
   */
  watch(items, (fresh) => {
    if (fresh === null || selection.value.length === 0) return;
    const byRef = new Map(fresh.map((item) => [item.ref, item]));
    let changed = false;
    selection.value = selection.value.map((entry) => {
      const item = byRef.get(entry.item.ref);
      if (item === undefined || JSON.stringify(item) === JSON.stringify(entry.item)) return entry;
      changed = true;
      const planned =
        item.estimate === entry.item.estimate ? entry.planned : plannedOf(item.estimate);
      return { item, planned };
    });
    if (changed) schedulePreview();
  });

  if (selection.value.length > 0) schedulePreview();

  // -------------------------------------------------------------------------------------------
  // Start

  /** Start: asks to confirm the warnings of the preview first. */
  function requestStart(): void {
    const current = preview.value?.warnings ?? [];
    if (current.length > 0) {
      startError.value = null;
      confirming.value = current;
    } else {
      void start([]);
    }
  }

  /** Starts the sprint; true when it started. */
  async function start(confirmed: readonly StartWarning[]): Promise<boolean> {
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
      return false;
    }
    confirming.value = null;
    resumeSprint.value = null;
    lastConfirmed.value = [];
    started.value = body;
    sprintTeam.value = body.team;
    activeSprint.value = body.sprint;
    activeSprintName.value = null;
    selection.value = [];
    preview.value = null;
    await onStarted(body);
    return true;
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

  /** The tasks a warning names, as the references shown. */
  function warningTasks(warning: StartWarning): string[] {
    if (warning.code !== 'tasks-without-story-points') return [];
    return warning.tasks.map((task) => {
      const found = selection.value.find((entry) => sameTask(task, entry.item));
      return found === undefined ? `${task.repo.path}#${String(task.number)}` : found.item.ref;
    });
  }

  /** Hides the result of the latest start. */
  function dismissStarted(): void {
    started.value = null;
  }

  /** Closes the confirmation of the warnings without starting. */
  function closeConfirm(): void {
    confirming.value = null;
  }

  const readOnly = <T>(state: Ref<T>) => computed(() => state.value);

  return {
    sprintsError: computed(() => sprintsApi.error.value),
    starting: computed(() => startApi.loading.value),
    activeSprint: readOnly(activeSprint),
    activeSprintName: readOnly(activeSprintName),
    sprintTeam: readOnly(sprintTeam),
    capacity: readOnly(capacity),
    selection: readOnly(selection),
    preview: readOnly(preview),
    checking: readOnly(checking),
    startError: readOnly(startError),
    confirming: readOnly(confirming),
    resumeSprint: readOnly(resumeSprint),
    lastConfirmed: readOnly(lastConfirmed),
    previewError: readOnly(previewError),
    started: readOnly(started),
    dismissStarted,
    closeConfirm,
    blockersByRef,
    selectedRefs,
    entries,
    totalPlannedSp,
    canStart,
    previewErrors,
    busy,
    loadSprints,
    loadCapacity,
    toggle,
    remove,
    setPlanned,
    clearSelection,
    requestStart,
    start,
    warningTasks,
  };
}
