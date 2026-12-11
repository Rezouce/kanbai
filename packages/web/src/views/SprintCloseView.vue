<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, shallowRef, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { ApiError } from '../api.js';
import { sectionFrom } from '../navigation.js';
import { repoKey } from '../components/backlog/backlog.js';
import {
  VALIDATE_DELAY_MS,
  closeProgressOf,
  fieldOf,
  initialDraft,
  invalidChecksOf,
  invalidHoursChecksOf,
  localRevisedTotal,
  needsComment,
  parseSp,
  plural,
  shortRef,
  storyPointsOptional,
  taskKey,
  type CloseResult,
  type TaskCheck,
  type ClosingPreparation,
  type ClosingTask,
  type TaskHoursCheck,
  type CheckViolation,
  type EntryDraft,
  type RepoCloseProgress,
  type ViolationField,
} from '../components/sprints/closing.js';
import { STATUS_LABELS, STATUS_TONES, type TaskStatus } from '../components/task/task.js';
import ClosingStatusSelect from '../components/sprints/ClosingStatusSelect.vue';
import { formatDuration, hoursText, parseHoursInput } from '../components/task/time.js';
import WarningList from '../components/sprints/WarningList.vue';
import { sprintTitle } from '../components/sprint/sprint.js';
import AppButton from '../components/ui/AppButton.vue';
import AppPill from '../components/ui/AppPill.vue';
import ConfirmDialog from '../components/ui/ConfirmDialog.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorBanner from '../components/ui/ErrorBanner.vue';
import { useApi } from '../composables/useApi.js';
import { useLatestRequest } from '../composables/useLatestRequest.js';
import { useRepoNames } from '../composables/useRepoNames.js';
import { useUnsavedChanges } from '../composables/useUnsavedChanges.js';

/**
 * `/sprints/close`: closes the active sprint. For each task the user enters Done SP and Remaining
 * SP (Remaining 0 and read-only for a Done task; Done 0 and Remaining the estimate prefilled for
 * a task still To do, following its status while untouched), and a comment as soon as the revised total typed
 * differs from the estimate at start (none for a task without estimate at start). An Abandoned
 * task has no remaining work: its Done SP and Remaining SP start empty and may stay so, and it
 * needs no comment. The first field to fill gets the focus. The server checks the entries as the user types
 * (`POST /api/sprints/active/closing/validate`, debounced); a refused field gets a red border,
 * its reason read by screen readers. "Close sprint" (or Enter) is enabled once the latest check
 * of the entries shown has no violation; the closing then opens the backlog, where the next
 * sprint starts, with a notice linking to the report of the closed sprint. A closing that stops
 * half way reports what was written in each repository. The status of a task without
 * closing comment can be changed from the form: it is written on the forge at once, and the
 * closing writes the status read from the forge.
 * Each task shows the working
 * hours tracked on it, which the user corrects when someone forgot to pause: the closing writes
 * them in the milestone descriptions.
 */
const router = useRouter();
const route = useRoute();
const { repoLabel, refLabel } = useRepoNames();
/** The way back: the screen that opened the closing (`?from=`), else the Kanban. */
const back = computed(() =>
  sectionFrom(route) === 'backlog'
    ? { to: '/backlog', label: 'Back to the Backlog' }
    : { to: '/kanban', label: 'Back to the Kanban' },
);
const form = ref<HTMLElement | null>(null);
const preparationApi = useApi();
const sprintsApi = useApi();
const validateApi = useApi();
const closeApi = useApi();

const preparation = shallowRef<ClosingPreparation | null>(null);
/** Team of the sprint being closed, kept once it is closed; null without team. */
const sprintTeam = shallowRef<string | null>(null);
const loadError = shallowRef<ApiError | null>(null);
const noActiveSprint = ref(false);
/** Repositories whose `Sprint <N>` milestone the closing writes, from `GET /api/sprints`. */
const sprintRepoCount = ref<number | null>(null);

const drafts = reactive<Record<string, EntryDraft>>({});
const acceptCorrupted = ref(false);
/** Hours typed, by task key; prefilled with the hours tracked. */
const hoursDrafts = reactive<Record<string, string>>({});

/** Checks of the latest validation, by task key, and the entries they were made for. */
const checks = shallowRef(new Map<string, TaskCheck>());
const hoursChecks = shallowRef(new Map<string, TaskHoursCheck>());
const canClose = ref(false);
const checkedEntries = ref<string | null>(null);
const validateError = shallowRef<ApiError | null>(null);

const closed = shallowRef<CloseResult | null>(null);
const incomplete = shallowRef<{ message: string; progress: RepoCloseProgress[] | null } | null>(
  null,
);

const tasks = computed<readonly ClosingTask[]>(() => preparation.value?.tasks ?? []);

/** Values typed and not written yet: leaving the screen or Refresh asks first. */
useUnsavedChanges(
  () =>
    closed.value === null &&
    tasks.value.some((task) => {
      const key = taskKey(task.ref);
      const hours = hoursDrafts[key];
      if (hours !== undefined && task.closing?.trackedHours === undefined) {
        if (hours !== hoursText(trackedOf(task))) return true;
      }
      const draft = drafts[key];
      if (draft === undefined || task.closing !== null) return false;
      const initial = initialDraft(task);
      return (
        draft.done !== initial.done ||
        draft.remaining !== initial.remaining ||
        draft.comment.trim() !== ''
      );
    }),
);
/** Tasks that still need an entry: those without a closing comment posted already. */
const openTasks = computed(() => tasks.value.filter((task) => task.closing === null));
const corruptedTasks = computed(() => openTasks.value.filter((task) => task.corruptedRecords));

const repoCount = computed(
  () =>
    sprintRepoCount.value ??
    new Set(tasks.value.map((task) => repoKey(task.ref.repo).toLowerCase())).size,
);

function draftOf(task: ClosingTask): EntryDraft {
  return (drafts[taskKey(task.ref)] ??= initialDraft(task));
}

function checkOf(task: ClosingTask): TaskCheck | undefined {
  return checks.value.get(taskKey(task.ref));
}

function showsComment(task: ClosingTask): boolean {
  return needsComment(task, draftOf(task));
}

/** Working hours tracked on a task up to now, 0 when the server gave none. */
function trackedOf(task: ClosingTask): number {
  const key = taskKey(task.ref);
  return preparation.value?.time.tasks.find((item) => taskKey(item.ref) === key)?.trackedHours ?? 0;
}

function hoursDraftOf(task: ClosingTask): string {
  if (task.closing?.trackedHours !== undefined) return hoursText(task.closing.trackedHours);
  return (hoursDrafts[taskKey(task.ref)] ??= hoursText(trackedOf(task)));
}

function setHoursDraft(task: ClosingTask, text: string): void {
  hoursDrafts[taskKey(task.ref)] = text;
}

/** Hours that are empty or not a number: not sent, and the sprint cannot close. */
function hoursNotANumber(task: ClosingTask): boolean {
  const hours = parseHoursInput(hoursDraftOf(task));
  return hours === null || Number.isNaN(hours);
}

function hoursMessagesOf(task: ClosingTask): { code: string; message: string }[] {
  if (hoursNotANumber(task)) {
    return [{ code: 'hours-not-a-number', message: 'Hours must be a number, 0 when none.' }];
  }
  return [...(hoursChecks.value.get(taskKey(task.ref))?.violations ?? [])];
}

const hoursTypingErrors = computed(() => tasks.value.some((task) => hoursNotANumber(task)));

/**
 * Story points that are not a number: sent empty, which the server accepts for an Abandoned
 * task, so the form itself keeps the sprint from closing.
 */
const spTypingTasks = computed(
  () =>
    new Set(
      openTasks.value
        .filter((task) => spNotANumber(task).length > 0)
        .map((task) => taskKey(task.ref)),
    ),
);
const spTypingErrors = computed(() => spTypingTasks.value.size > 0);

/** The hours sent to the server: every task, as typed. */
const hours = computed(() =>
  tasks.value.flatMap((task) => {
    if (task.closing?.trackedHours !== undefined) return [];
    const value = parseHoursInput(hoursDraftOf(task));
    return value === null || Number.isNaN(value)
      ? []
      : [
          {
            repo: { host: task.ref.repo.host, path: task.ref.repo.path },
            number: task.ref.number,
            hours: value,
          },
        ];
  }),
);

/** The entries sent to the server: the comment only while its field is shown. */
const entries = computed(() =>
  openTasks.value.map((task) => {
    const draft = draftOf(task);
    const comment = draft.comment.trim();
    return {
      repo: { host: task.ref.repo.host, path: task.ref.repo.path },
      number: task.ref.number,
      doneSp: parseSp(draft.done) ?? null,
      remainingSp: task.status === 'done' ? 0 : (parseSp(draft.remaining) ?? null),
      ...(showsComment(task) && comment !== '' ? { comment } : {}),
    };
  }),
);

const request = computed(() => ({
  entries: entries.value,
  hours: hours.value,
  ...(preparation.value === null ? {} : { sprint: preparation.value.sprint }),
  ...(acceptCorrupted.value ? { acceptCorruptedRecords: true as const } : {}),
}));
const requestText = computed(() => JSON.stringify(request.value));

/** The latest check wins; it waits for the user to stop typing. */
const validation = useLatestRequest();
/** A check is waiting or on its way. */
const checking = computed(() => validation.scheduled.value || validateApi.loading.value);
/** The checks shown belong to the entries shown, and no check is on its way. */
const upToDate = computed(
  () => checkedEntries.value === requestText.value && !validateApi.loading.value,
);
/** Tasks whose status is being written on the forge: the closing waits for them. */
const savingStatuses = ref(new Set<string>());

function onStatusSaving(task: ClosingTask, saving: boolean): void {
  const next = new Set(savingStatuses.value);
  if (saving) next.add(taskKey(task.ref));
  else next.delete(taskKey(task.ref));
  savingStatuses.value = next;
}

/**
 * A status of a task shown is being written. A task the sprint read again no longer shows does
 * not count: its select is gone and will not say when its write ends.
 */
const writingStatus = computed(() =>
  tasks.value.some((task) => savingStatuses.value.has(taskKey(task.ref))),
);

// A sprint closed or replaced since it was read cannot be closed from this form, nor while a
// status it would write is still on its way.
const closable = computed(
  () =>
    upToDate.value &&
    canClose.value &&
    !hoursTypingErrors.value &&
    !spTypingErrors.value &&
    closed.value === null &&
    !sprintGone.value &&
    !writingStatus.value,
);
/** Tasks refused by the server or with story points that are not a number. */
const violationCount = computed(
  () =>
    new Set([
      ...[...checks.value.entries()]
        .filter(([, check]) => check.violations.length > 0)
        .map(([key]) => key),
      ...spTypingTasks.value,
    ]).size,
);
const hoursViolationCount = computed(
  () => tasks.value.filter((task) => hoursMessagesOf(task).length > 0).length,
);

/**
 * Refused checks that say the sprint changed on the forge since it was read: a task the table
 * does not show (added to the milestone), or a task no longer in it. Only a new read fixes them.
 */
const strayChecks = computed(() => {
  const shown = new Set(tasks.value.map((task) => taskKey(task.ref)));
  return [...checks.value.entries()]
    .filter(
      ([key, check]) =>
        check.violations.length > 0 &&
        (!shown.has(key) || check.violations.some((v) => v.code === 'not-in-sprint')),
    )
    .map(([, check]) => check);
});

/** Refusals that say the sprint read is no longer the active one: closed, or replaced. */
const SPRINT_GONE: ReadonlySet<string> = new Set(['no-active-sprint', 'sprint-mismatch']);
const sprintGone = computed(
  () => validateError.value !== null && SPRINT_GONE.has(validateError.value.code),
);

/** Violations of a check that are about one field, or about the task as a whole. */
function violationsOf(task: ClosingTask, field: ViolationField): CheckViolation[] {
  return (checkOf(task)?.violations ?? []).filter((violation) => fieldOf(violation) === field);
}

function notANumber(text: string): boolean {
  return parseSp(text) === undefined;
}

/** The story points fields of a task whose text is not a number (Remaining is 0 when Done). */
function spNotANumber(task: ClosingTask): ('done' | 'remaining')[] {
  const draft = draftOf(task);
  return [
    ...(notANumber(draft.done) ? (['done'] as const) : []),
    ...(task.status !== 'done' && notANumber(draft.remaining) ? (['remaining'] as const) : []),
  ];
}

function invalid(task: ClosingTask, field: 'done' | 'remaining' | 'comment'): boolean {
  if (field !== 'comment' && notANumber(draftOf(task)[field])) return true;
  return violationsOf(task, field).length > 0;
}

/** Messages shown under a task: the typing errors, then the server's violations. */
function messagesOf(task: ClosingTask): { code: string; message: string }[] {
  // A task whose closing comment is posted only has its hours left to enter.
  if (task.closing !== null) return hoursMessagesOf(task);
  const typing = spNotANumber(task);
  const local = typing.map((field) =>
    field === 'done'
      ? { code: 'done-not-a-number', message: 'Done story points must be a number.' }
      : { code: 'remaining-not-a-number', message: 'Remaining story points must be a number.' },
  );
  const server = (checkOf(task)?.violations ?? []).filter(
    // A field that is not a number is sent empty: its "required" violation would mislead.
    (violation) =>
      !(
        (violation.code === 'done-required' && typing.includes('done')) ||
        (violation.code === 'remaining-required' && typing.includes('remaining'))
      ),
  );
  return [...local, ...server, ...hoursMessagesOf(task)];
}

function messageId(task: ClosingTask): string {
  return `closing-messages-${taskKey(task.ref).replace(/[^a-z0-9]+/g, '-')}`;
}

function optionalHintId(task: ClosingTask): string {
  return `closing-optional-${taskKey(task.ref).replace(/[^a-z0-9]+/g, '-')}`;
}

/**
 * Attributes of a story points field: its description (the messages, and the visible hint of a
 * task whose story points may stay empty), and for such a task the `data-optional` marker that
 * keeps the first focus away from it.
 */
function spFieldAttributes(task: ClosingTask): Record<string, string> {
  return storyPointsOptional(task)
    ? {
        'aria-describedby': `${optionalHintId(task)} ${messageId(task)}`,
        'data-optional': '',
      }
    : { 'aria-describedby': messageId(task) };
}

function sp(value: number | null | undefined): string {
  return value === null || value === undefined ? '-' : String(value);
}

/**
 * A status changed from the form, already written on the forge: the row follows it, and the
 * entries are checked again, since the rules depend on whether the task is Done.
 */
function onStatusChanged(
  task: ClosingTask,
  { status, assignee }: { status: TaskStatus; assignee: string | null },
): void {
  const current = preparation.value;
  if (current === null) return;
  const draft = draftOf(task);
  const before = initialDraft(task);
  if (draft.done === before.done && draft.remaining === before.remaining) {
    // Values the form filled itself, never touched: they follow the new status.
    const after = initialDraft({ ...task, status });
    draft.done = after.done;
    draft.remaining = after.remaining;
  } else if (task.status === 'done' && status !== 'done' && draft.remaining.trim() === '0') {
    // The 0 of a Done task is not an estimate of what remains once it is open again.
    draft.remaining = '';
  }
  const key = taskKey(task.ref);
  preparation.value = {
    ...current,
    tasks: current.tasks.map((item) =>
      taskKey(item.ref) === key ? { ...item, status, assignee } : item,
    ),
  };
  void validate();
}

/** The request of the check on its way, so that it is not sent twice. */
let pendingText: string | null = null;

async function validate(): Promise<void> {
  validation.cancel();
  if (preparation.value === null || closed.value !== null) return;
  const isLatest = validation.begin();
  const sent = requestText.value;
  const body = request.value;
  pendingText = sent;
  let answer;
  try {
    answer = await validateApi.send((api) =>
      api.api.sprints.active.closing.validate.$post({ json: body }),
    );
  } catch (failure) {
    if (isLatest()) {
      pendingText = null;
      validateError.value = ApiError.from(failure);
    }
    return;
  }
  // An answer for entries changed since is dropped: a newer check is on its way.
  if (!isLatest()) return;
  pendingText = null;
  validateError.value = null;
  applyChecks(answer.checks, answer.canClose, sent);
  hoursChecks.value = new Map(answer.hoursChecks.map((check) => [taskKey(check.ref), check]));
  // The entries went back to an earlier state while this check was on its way.
  if (requestText.value !== sent) scheduleValidation();
}

function applyChecks(list: readonly TaskCheck[], ok: boolean, sent: string): void {
  checks.value = new Map(list.map((check) => [taskKey(check.ref), check]));
  canClose.value = ok;
  checkedEntries.value = sent;
}

function scheduleValidation(): void {
  validation.schedule(() => void validate(), VALIDATE_DELAY_MS);
}

watch(requestText, (next) => {
  if (preparation.value === null || closed.value !== null) return;
  if (next === pendingText || (next === checkedEntries.value && validateError.value === null)) {
    // Back to the entries checked, or being checked: nothing new to ask.
    validation.cancel();
    return;
  }
  scheduleValidation();
});

/** Reads the sprint again, keeping what the user typed. */
async function reloadSprint(): Promise<void> {
  await Promise.all([loadSprintRepos(), loadPreparation()]);
}

async function loadPreparation(): Promise<void> {
  let body;
  try {
    body = await preparationApi.send((api) => api.api.sprints.active.closing.$get());
  } catch (failure) {
    const error = ApiError.from(failure);
    if (error.code === 'no-active-sprint') {
      noActiveSprint.value = true;
      incomplete.value = null;
      preparation.value = null;
      loadError.value = null;
    } else {
      loadError.value = error;
    }
    return;
  }
  loadError.value = null;
  noActiveSprint.value = false;
  if (preparation.value !== null && preparation.value.sprint !== body.sprint) {
    // Another sprint: what was typed for the previous one does not apply, even to a task
    // carried over.
    for (const key of Object.keys(drafts)) Reflect.deleteProperty(drafts, key);
    for (const key of Object.keys(hoursDrafts)) Reflect.deleteProperty(hoursDrafts, key);
    checks.value = new Map();
    hoursChecks.value = new Map();
    checkedEntries.value = null;
    acceptCorrupted.value = false;
    // The partial closing it reports was for the previous sprint.
    incomplete.value = null;
  }
  const first = preparation.value === null;
  preparation.value = body;
  sprintTeam.value = body.team;
  for (const task of body.tasks) draftOf(task);
  if (first) void focusFirstField();
  // The prefilled values are checked right away.
  await validate();
}

/** Puts the focus in the first empty field that needs a value, else the first field. */
async function focusFirstField(): Promise<void> {
  await nextTick();
  const fields = [
    ...(form.value?.querySelectorAll<HTMLInputElement>(
      '[data-testid="closing-done"], [data-testid="closing-remaining"]:not([readonly])',
    ) ?? []),
  ];
  (
    fields.find((field) => field.value.trim() === '' && !field.hasAttribute('data-optional')) ??
    fields[0]
  )?.focus();
}

/** Enter closes the sprint with what is typed, once checked: it opens the confirmation. */
async function onEnter(event: KeyboardEvent): Promise<void> {
  // Only from a one-line field: Enter keeps following links, pressing buttons and adding
  // lines to the comment.
  const target = event.target;
  if (!(target instanceof HTMLInputElement) || target.type !== 'text') return;
  event.preventDefault();
  if (!upToDate.value) await validate();
  if (closable.value) {
    form.value?.querySelector<HTMLButtonElement>('[data-testid="confirm-trigger"]')?.click();
  }
}

async function loadSprintRepos(): Promise<void> {
  const body = await sprintsApi.call((api) => api.api.sprints.$get({ query: {} }));
  const active = body?.sprints.find((sprint) => sprint.number === body.activeSprint);
  if (active !== undefined) {
    sprintRepoCount.value = active.repos.length;
  }
}

onMounted(() => {
  void loadSprintRepos();
  void loadPreparation();
});

const consequences = computed(() => {
  const sprint = sprintTitle(preparation.value?.sprint ?? 0, sprintTeam.value);
  return [
    `Post a closing comment on ${plural(openTasks.value.length, 'task', 'tasks')}.`,
    `Close the ${sprint} milestones in ${plural(repoCount.value, 'repository', 'repositories')}, with a summary and the hours of each task in their description and today as due date.`,
    'Queue the tasks still open and not Done for the next sprint (next-sprint label): the next sprint start selects them.',
    'Nothing is rolled back if a forge fails half way: closing again finishes the rest.',
  ];
});

async function closeSprint(): Promise<void> {
  const body = request.value;
  const sent = requestText.value;
  try {
    closed.value = await closeApi.send((api) => api.api.sprints.active.close.$post({ json: body }));
    incomplete.value = null;
    await router.push({
      path: '/backlog',
      state: {
        closedSprint: {
          title: sprintTitle(closed.value.sprint, sprintTeam.value),
          number: closed.value.sprint,
        },
      },
    });
  } catch (failure) {
    const error = ApiError.from(failure);
    if (error.code === 'sprint-close-incomplete') {
      incomplete.value = { message: error.message, progress: closeProgressOf(error.details) };
      // Tasks commented on now need no entry: read the sprint again.
      await loadPreparation();
      return;
    }
    if (SPRINT_GONE.has(error.code)) validateError.value = error;
    if (error.code === 'invalid-entries') {
      const refused = invalidChecksOf(error.details);
      if (refused !== null) applyChecks(refused, false, sent);
    }
    if (error.code === 'invalid-hours') {
      const refused = invalidHoursChecksOf(error.details);
      if (refused !== null) {
        hoursChecks.value = new Map(refused.map((check) => [taskKey(check.ref), check]));
        canClose.value = false;
      }
    }
    throw error;
  }
}

function progressLabel(progress: RepoCloseProgress): string {
  const parts = [
    `${plural(progress.commented.length, 'closing comment', 'closing comments')} posted`,
  ];
  if (progress.reestimated.length > 0) {
    parts.push(`${plural(progress.reestimated.length, 'estimate', 'estimates')} carried over`);
  }
  if (progress.partlyReestimated.length > 0) {
    parts.push(
      `${plural(progress.partlyReestimated.length, 'estimate', 'estimates')} partly carried over`,
    );
  }
  if (progress.carriedOver.length > 0) {
    parts.push(
      `${plural(progress.carriedOver.length, 'unfinished task', 'unfinished tasks')} moved to the next sprint`,
    );
  }
  parts.push(`milestone ${progress.milestoneClosed ? 'closed' : 'not closed'}`);
  return parts.join(', ');
}

const inputClass =
  'min-h-8 w-21 rounded-control border border-border-strong bg-surface px-2 text-right text-[13px] text-text tabular-nums read-only:bg-surface-hover read-only:text-text-secondary aria-invalid:border-danger';
const numberCell = 'px-3 py-2 text-right whitespace-nowrap tabular-nums';
</script>

<template>
  <div
    ref="form"
    class="flex flex-col gap-4"
    data-testid="view-sprint-close"
    @keydown.enter="onEnter"
  >
    <p v-if="preparation === null && preparationApi.loading.value" class="m-0 text-[13px]">
      Loading…
    </p>
    <ErrorBanner v-if="loadError" :error="loadError" title="The sprint cannot be read." />

    <EmptyState
      v-if="noActiveSprint && closed === null"
      title="No active sprint"
      icon="sprints"
      data-testid="closing-no-sprint"
    >
      <template #description>
        <p class="m-0">There is no open sprint milestone to close.</p>
      </template>
      <RouterLink
        to="/backlog?plan=1"
        class="text-[13px] font-semibold text-accent-text"
        data-testid="closing-start-sprint"
        >Start a sprint</RouterLink
      >
    </EmptyState>

    <section
      v-if="incomplete"
      role="alert"
      class="flex flex-col gap-2 rounded-card border border-danger-border bg-danger-soft px-4 py-3 text-[13px] text-danger-text"
      data-testid="closing-incomplete"
    >
      <p class="m-0 font-semibold">The sprint was only partly closed.</p>
      <p class="m-0">{{ incomplete.message }}</p>
      <ul v-if="incomplete.progress" class="m-0 list-none p-0">
        <li
          v-for="progress in incomplete.progress"
          :key="repoKey(progress.repo)"
          data-testid="closing-repo-report"
          :data-complete="String(progress.complete)"
        >
          <strong>{{ repoLabel(progress.repo) }}</strong>:
          {{ progress.complete ? 'done' : 'not finished' }} ({{ progressLabel(progress) }})
        </li>
      </ul>
      <p class="m-0">Fix the problem, then close the sprint again to finish.</p>
    </section>

    <div v-if="preparation && closed === null" class="flex flex-col gap-4">
      <div class="flex flex-wrap items-baseline gap-2">
        <h2 class="m-0 text-base font-semibold" data-testid="closing-title">
          {{ sprintTitle(preparation.sprint, preparation.team) }}
        </h2>
        <span v-if="preparation.startedOn" class="text-[13px] text-text-muted"
          >started on {{ preparation.startedOn }}</span
        >
        <span class="flex-1" />
        <span class="text-xs text-text-muted">{{ plural(tasks.length, 'task', 'tasks') }}</span>
      </div>

      <WarningList title="The sprint milestones need attention." :warnings="preparation.warnings" />

      <label
        v-if="corruptedTasks.length > 0"
        class="flex items-start gap-2 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
      >
        <input
          v-model="acceptCorrupted"
          type="checkbox"
          class="mt-0.5"
          data-testid="closing-accept-corrupted"
        />
        <span>
          {{ plural(corruptedTasks.length, 'task has', 'tasks have') }} a sprint comment KanbAI
          cannot read ({{ corruptedTasks.map((task) => refLabel(task.ref)).join(', ') }}). Repair it
          on the forge, or close {{ corruptedTasks.length === 1 ? 'it' : 'them' }} anyway as Not
          planned.
        </span>
      </label>

      <div
        v-if="strayChecks.length > 0 || sprintGone"
        role="alert"
        class="flex items-start gap-2.5 rounded-control border border-border bg-warning-soft px-3 py-2 text-[13px] text-warning-text"
        data-testid="closing-sprint-changed"
      >
        <div class="flex min-w-0 flex-1 flex-col gap-1">
          <p class="m-0 font-semibold">
            The sprint changed on the forge since this screen read it.
          </p>
          <p v-if="sprintGone && validateError" class="m-0" data-testid="closing-sprint-gone">
            {{ validateError.message }}
          </p>
          <ul v-if="strayChecks.length > 0" class="m-0 list-none p-0">
            <li
              v-for="check in strayChecks"
              :key="taskKey(check.ref)"
              data-testid="closing-stray"
              :data-code="check.violations[0]?.code"
            >
              {{ refLabel(check.ref) }}: {{ check.violations.map((v) => v.message).join(' ') }}
            </li>
          </ul>
          <p class="m-0">
            Read it again: what you typed is kept, unless another sprint is now active.
          </p>
        </div>
        <AppButton
          size="sm"
          icon="refresh"
          :disabled="preparationApi.loading.value"
          data-testid="closing-reload"
          @click="reloadSprint"
          >Read the sprint again</AppButton
        >
      </div>

      <EmptyState
        v-if="tasks.length === 0"
        title="The sprint has no task"
        icon="sprints"
        data-testid="closing-empty"
      >
        <template #description>
          <p class="m-0">Closing it only closes its milestones.</p>
        </template>
      </EmptyState>

      <div v-else class="overflow-x-auto rounded-card border border-border bg-surface">
        <table class="w-full min-w-200 border-collapse text-[13px]" data-testid="closing-table">
          <thead class="text-left text-xs text-text-secondary">
            <tr class="border-b border-border">
              <th scope="col" class="px-3 py-2 font-medium">Task</th>
              <th scope="col" class="px-3 py-2 font-medium">Status</th>
              <th scope="col" class="px-3 py-2 font-medium">Planned</th>
              <th scope="col" :class="numberCell" class="font-medium">Estimate at start</th>
              <th scope="col" :class="numberCell" class="font-medium">Planned SP</th>
              <th scope="col" :class="numberCell" class="font-medium">Done SP</th>
              <th scope="col" :class="numberCell" class="font-medium">Remaining SP</th>
              <th scope="col" :class="numberCell" class="font-medium">Revised total</th>
              <th scope="col" :class="numberCell" class="font-medium">Hours</th>
            </tr>
          </thead>
          <tbody
            v-for="task in tasks"
            :key="taskKey(task.ref)"
            class="border-b border-border last:border-b-0"
            data-testid="closing-task"
            :data-ref="shortRef(task.ref)"
          >
            <tr>
              <td class="px-3 py-2">
                <a
                  :href="task.webUrl"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="block font-medium text-text"
                  >{{ task.title }}</a
                >
                <span class="flex flex-wrap gap-x-2 text-xs text-text-muted">
                  <span data-testid="closing-repo">{{ refLabel(task.ref) }}</span>
                  <span data-testid="closing-assignee">{{ task.assignee ?? 'Unassigned' }}</span>
                </span>
              </td>
              <td class="px-3 py-2">
                <AppPill
                  v-if="task.closing"
                  :tone="STATUS_TONES[task.status]"
                  data-testid="closing-status"
                  >{{ STATUS_LABELS[task.status] }}</AppPill
                >
                <ClosingStatusSelect
                  v-else
                  :task="task"
                  :disabled="closeApi.loading.value"
                  @changed="(change) => onStatusChanged(task, change)"
                  @saving="(saving) => onStatusSaving(task, saving)"
                />
              </td>
              <td class="px-3 py-2 whitespace-nowrap" data-testid="closing-planned">
                {{ task.planned ? 'Planned' : 'Not planned' }}
              </td>
              <td :class="numberCell" data-testid="closing-estimate">
                {{ sp(task.estimateAtStart) }}
              </td>
              <td :class="numberCell" data-testid="closing-planned-sp">{{ sp(task.plannedSp) }}</td>
              <template v-if="task.closing">
                <td :class="numberCell">{{ sp(task.closing.doneSp) }}</td>
                <td :class="numberCell">{{ sp(task.closing.remainingSp) }}</td>
                <td :class="numberCell" class="font-semibold" data-testid="closing-revised">
                  {{ sp(task.closing.revisedTotal) }}
                </td>
              </template>
              <template v-else>
                <td :class="numberCell">
                  <input
                    v-model="draftOf(task).done"
                    type="text"
                    inputmode="decimal"
                    :class="inputClass"
                    :aria-label="`Done story points of ${task.title}`"
                    :aria-invalid="invalid(task, 'done') ? 'true' : undefined"
                    v-bind="spFieldAttributes(task)"
                    data-testid="closing-done"
                  />
                </td>
                <td :class="numberCell">
                  <input
                    v-if="task.status === 'done'"
                    value="0"
                    type="text"
                    readonly
                    :class="inputClass"
                    :aria-label="`Remaining story points of ${task.title}`"
                    title="The task is Done: nothing remains."
                    data-testid="closing-remaining"
                  />
                  <input
                    v-else
                    v-model="draftOf(task).remaining"
                    type="text"
                    inputmode="decimal"
                    :class="inputClass"
                    :aria-label="`Remaining story points of ${task.title}`"
                    :aria-invalid="invalid(task, 'remaining') ? 'true' : undefined"
                    v-bind="spFieldAttributes(task)"
                    data-testid="closing-remaining"
                  />
                </td>
                <td :class="numberCell" class="font-semibold" data-testid="closing-revised">
                  {{ sp(localRevisedTotal(task, draftOf(task))) }}
                </td>
              </template>
              <td :class="numberCell">
                <input
                  :value="hoursDraftOf(task)"
                  type="text"
                  inputmode="decimal"
                  :class="inputClass"
                  :title="`Tracked: ${formatDuration(trackedOf(task))} of working hours`"
                  :aria-label="`Hours spent on ${task.title}`"
                  :readonly="task.closing?.trackedHours !== undefined"
                  :aria-invalid="hoursMessagesOf(task).length > 0 ? 'true' : undefined"
                  :aria-describedby="messageId(task)"
                  data-testid="closing-hours"
                  @input="setHoursDraft(task, ($event.target as HTMLInputElement).value)"
                />
              </td>
            </tr>
            <tr v-if="task.closing">
              <td
                colspan="9"
                class="px-3 pb-2 text-xs text-text-muted"
                data-testid="closing-posted"
              >
                Closing comment already posted by an earlier attempt{{
                  task.closing.comment ? `: ${task.closing.comment}` : '.'
                }}
              </td>
            </tr>
            <tr v-else-if="storyPointsOptional(task)">
              <td
                :id="optionalHintId(task)"
                colspan="9"
                class="px-3 pb-2 text-xs text-text-muted"
                data-testid="closing-optional"
              >
                The task is Abandoned: Done SP and Remaining SP may stay empty, and Remaining SP is
                0 when given.
              </td>
            </tr>
            <tr v-else-if="showsComment(task)">
              <td colspan="9" class="px-3 pb-2">
                <label
                  class="flex max-w-160 flex-col gap-1 text-xs font-medium text-text-secondary"
                >
                  Comment (the revised total differs from the estimate at start)
                  <textarea
                    v-model="draftOf(task).comment"
                    rows="2"
                    placeholder="Explain the gap with the estimate at start…"
                    class="rounded-control border border-border-strong bg-surface px-2.5 py-1.5 text-[13px] font-normal text-text placeholder:text-text-muted aria-invalid:border-danger"
                    :aria-invalid="invalid(task, 'comment') ? 'true' : undefined"
                    :aria-describedby="messageId(task)"
                    data-testid="closing-comment"
                  />
                </label>
              </td>
            </tr>
            <tr v-if="messagesOf(task).length > 0">
              <td colspan="9" class="p-0">
                <ul :id="messageId(task)" class="sr-only">
                  <li
                    v-for="message in messagesOf(task)"
                    :key="message.code"
                    data-testid="closing-violation"
                    :data-code="message.code"
                  >
                    {{ message.message }}
                  </li>
                </ul>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <ErrorBanner
        v-if="validateError && !checking && !sprintGone"
        :error="validateError"
        title="The entries cannot be checked."
      >
        <AppButton size="sm" data-testid="closing-check-again" @click="validate"
          >Check again</AppButton
        >
      </ErrorBanner>
    </div>

    <div class="flex flex-wrap items-center gap-2">
      <RouterLink
        :to="back.to"
        class="text-[13px] font-semibold text-accent-text"
        data-testid="closing-back"
        >{{ back.label }}</RouterLink
      >
      <template v-if="preparation && closed === null">
        <span class="flex-1" />
        <span
          v-if="upToDate && violationCount > 0"
          class="text-xs text-danger-text"
          data-testid="closing-hint"
        >
          {{ plural(violationCount, 'task needs', 'tasks need') }} a correction before the sprint
          can close.
        </span>
        <span
          v-else-if="hoursViolationCount > 0"
          class="text-xs text-danger-text"
          data-testid="closing-hours-hint"
        >
          Correct the hours of {{ plural(hoursViolationCount, 'task', 'tasks') }} before the sprint
          can close.
        </span>
        <span v-else-if="checking" class="text-xs text-text-muted" data-testid="closing-checking"
          >Checking…</span
        >
        <ConfirmDialog
          trigger-label="Close sprint"
          trigger-variant="primary"
          :trigger-disabled="!closable"
          :title="`Close ${sprintTitle(preparation.sprint, preparation.team)}?`"
          :consequences="consequences"
          confirm-label="Close sprint"
          :action="closeSprint"
        />
      </template>
    </div>
  </div>
</template>
