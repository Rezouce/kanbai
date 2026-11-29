<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import { useOptimisticField } from '../../composables/useOptimisticField.js';
import AppIcon from '../ui/AppIcon.vue';
import { PILL_TONES } from '../ui/pill.js';
import SaveStatus from '../ui/SaveStatus.vue';
import UserAvatar from '../ui/UserAvatar.vue';
import {
  PRIORITIES,
  parseStoryPoints,
  priorityOf,
  repoKey,
  rowState,
  taskParam,
  taskRoute,
  type BacklogItem,
  type Priority,
} from './backlog.js';

/**
 * One task of the backlog (v1 `BacklogView` row, without drag and drop). The whole card opens
 * the task. The band on the left tells its state (blocked, needs attention, in progress,
 * Ready). The 👍 button approves the task, or withdraws the user's approval.
 * The priority, the type and the story points are edited in place: the new value shows at once,
 * a spinner runs while the forge is written, then a check, or a cross and the old value back.
 * A write emits `updated`, a refusal `failed`.
 */
const props = defineProps<{
  item: BacklogItem;
  /** Type keys of the task's repository, empty when its rules are not known. */
  types: readonly string[];
  /** Display name of the repository, null to show `host/path`. */
  repoName?: string | null;
  /** Login of the current user on the task's host, null when unknown. */
  me?: string | null;
}>();
const emit = defineEmits<{ updated: []; failed: [error: ApiError] }>();

const router = useRouter();
const { send } = useApi();

const state = computed(() => rowState(props.item));
const approvals = computed(() => {
  const { valid, required } = props.item.approvals;
  return `${String(valid)}/${required === null ? '-' : String(required)}`;
});
const approvalsTitle = computed(() => {
  const { valid, stale, required } = props.item.approvals;
  const need = required === null ? 'unknown type, no requirement' : `${String(required)} required`;
  const old = stale > 0 ? `, ${String(stale)} given before the last change no longer count` : '';
  return `${String(valid)} approval${valid === 1 ? '' : 's'} (${need})${old}`;
});

const STRIPES: Record<ReturnType<typeof rowState>['state'], string> = {
  blocked: 'bg-danger',
  attention: 'bg-warning',
  'in-progress': 'bg-accent',
  ready: 'bg-success',
  none: 'bg-transparent',
};

/** Whether the current user's 👍 counts: the button then withdraws it. */
const approvedByMe = computed(() => {
  const me = props.me?.toLowerCase();
  return me !== undefined && props.item.approvals.validBy.some((user) => user.toLowerCase() === me);
});
const approving = ref<'idle' | 'saving' | 'saved' | 'failed'>('idle');

async function toggleApproval(): Promise<void> {
  if (approving.value === 'saving') return;
  approving.value = 'saving';
  const endpoint = (api: Parameters<Parameters<typeof send>[0]>[0]) =>
    api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}'].approval;
  try {
    await write((api) =>
      approvedByMe.value
        ? endpoint(api).$delete({ param: taskParam(props.item) })
        : endpoint(api).$post({ param: taskParam(props.item) }),
    );
    approving.value = 'saved';
  } catch {
    approving.value = 'failed';
  }
  setTimeout(() => {
    if (approving.value !== 'saving') approving.value = 'idle';
  }, 2000);
}

async function write(request: Parameters<typeof send>[0]): Promise<void> {
  try {
    await send(request);
  } catch (error) {
    emit('failed', ApiError.from(error));
    throw error;
  }
  emit('updated');
}

const priority = useOptimisticField(
  () => props.item.priority,
  (value: Priority) =>
    write((api) =>
      api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}'].priority.$put({
        param: taskParam(props.item),
        json: { priority: value },
      }),
    ),
);

const type = useOptimisticField(
  () => props.item.type,
  (value: string | null) =>
    write((api) =>
      api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}'].type.$put({
        param: taskParam(props.item),
        json: { type: value ?? '' },
      }),
    ),
);

const points = useOptimisticField(
  () => props.item.estimate,
  (value: number | null) =>
    write((api) =>
      api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}']['story-points'].$put({
        param: taskParam(props.item),
        json: { storyPoints: value },
      }),
    ),
);

/** The repository's types, plus the task's own when `.kanbai.yaml` does not list it. */
const typeOptions = computed(() => {
  const current = type.value.value;
  return current === null || props.types.includes(current)
    ? props.types
    : [...props.types, current];
});

const pointsText = ref('');
watch(
  () => points.value.value,
  (value) => (pointsText.value = value === null ? '' : String(value)),
  { immediate: true },
);
const pointsInvalid = ref(false);

function commitPoints(): void {
  const parsed = parseStoryPoints(pointsText.value);
  if (parsed === null) {
    pointsInvalid.value = true;
    emit(
      'failed',
      new ApiError(0, 'invalid-story-points', `"${pointsText.value.trim()}" is not 0 or more.`),
    );
    pointsText.value = points.value.value === null ? '' : String(points.value.value);
    setTimeout(() => (pointsInvalid.value = false), 2000);
    return;
  }
  void points.set(parsed ?? null);
}

const onSelect = (event: Event): string => (event.target as HTMLSelectElement).value;

/** A click on the card opens the task, unless it lands on a control or ends a text selection. */
function onRowClick(event: MouseEvent): void {
  const target = event.target as Element | null;
  if (target?.closest('a, button, input, select, textarea, label') != null) return;
  if ((window.getSelection()?.toString() ?? '') !== '') return;
  const route = taskRoute(props.item.ref);
  if (event.metaKey || event.ctrlKey) {
    window.open(router.resolve(route).href, '_blank', 'noopener');
    return;
  }
  void router.push(route);
}

/** A select drawn as a pill that fits its value, with a chevron that shows it can be changed. */
const pillSelect =
  'cursor-pointer appearance-none rounded-full border border-transparent py-0 pr-5 pl-2 text-[11px] leading-4.5 font-medium [field-sizing:content] outline-offset-1 hover:border-border-strong focus-visible:outline-2 focus-visible:outline-accent disabled:cursor-not-allowed';
const pillChevron =
  'pointer-events-none absolute right-1.5 opacity-50 transition-opacity group-hover:opacity-100 group-focus-within:opacity-100';
</script>

<template>
  <li
    class="relative flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1.5 overflow-hidden rounded-card border border-border bg-surface py-2.5 pr-3 pl-4 transition-colors hover:border-border-strong"
    data-testid="backlog-row"
    :data-ref="item.ref"
    :data-state="state.state"
    @click="onRowClick"
  >
    <span
      class="absolute inset-y-0 left-0 w-1"
      :class="STRIPES[state.state]"
      :title="state.label"
      aria-hidden="true"
      data-testid="row-state"
    />
    <span class="sr-only" data-testid="row-state-label">{{ state.label }}</span>

    <span class="flex w-22 items-center gap-1">
      <span class="group relative inline-flex items-center">
        <select
          :value="priority.value.value"
          :aria-label="`Priority of ${item.ref}`"
          :class="[pillSelect, PILL_TONES[priorityOf(priority.value.value).tone]]"
          data-testid="row-priority"
          :data-priority="priority.value.value"
          @change="priority.set(onSelect($event) as Priority)"
        >
          <option v-for="choice in PRIORITIES" :key="choice.value" :value="choice.value">
            {{ choice.label }}
          </option>
        </select>
        <AppIcon name="chevron" :size="10" :class="pillChevron" />
      </span>
      <SaveStatus :state="priority.state.value" class="w-3" data-testid="row-priority-status" />
    </span>

    <div class="flex min-w-48 flex-1 flex-col">
      <RouterLink
        :to="taskRoute(item.ref)"
        class="truncate font-semibold text-text no-underline hover:underline"
        data-testid="row-title"
        >{{ item.title }}</RouterLink
      >
      <span class="text-[11px] text-text-muted">
        <span data-testid="row-repo">{{ repoName ?? repoKey(item.repo) }}</span>
        <span data-testid="row-number"> #{{ item.number }}</span>
      </span>
    </div>

    <div
      class="ml-auto flex flex-wrap items-center justify-end gap-3 max-sm:ml-0 max-sm:w-full max-sm:justify-start"
    >
      <span class="flex items-center gap-1 sm:min-w-44 sm:justify-end">
        <span class="group relative inline-flex items-center">
          <select
            :value="type.value.value ?? ''"
            :aria-label="`Type of ${item.ref}`"
            :disabled="typeOptions.length === 0"
            :title="typeOptions.length === 0 ? 'The rules of this repository cannot be read.' : ''"
            :class="[pillSelect, PILL_TONES[type.value.value === null ? 'neutral' : 'violet']]"
            data-testid="row-type"
            @change="type.set(onSelect($event))"
          >
            <option v-if="type.value.value === null" value="" disabled>No type</option>
            <option v-for="key in typeOptions" :key="key" :value="key">
              {{ key }}{{ types.includes(key) ? '' : ' (unknown)' }}
            </option>
          </select>
          <AppIcon name="chevron" :size="10" :class="pillChevron" />
        </span>
        <SaveStatus :state="type.state.value" class="w-3" data-testid="row-type-status" />
      </span>

      <span class="flex w-20 items-center justify-end gap-1" title="Story points">
        <label
          class="inline-flex h-5 cursor-text items-center gap-1 rounded-full border px-2 text-[11px] transition-colors hover:border-border-strong focus-within:border-accent focus-within:bg-surface"
          :class="[
            pointsInvalid ? 'border-danger' : 'border-transparent',
            points.value.value === null ? 'bg-transparent' : 'bg-surface-hover',
          ]"
        >
          <input
            v-model="pointsText"
            type="text"
            inputmode="decimal"
            placeholder="SP"
            :aria-label="`Story points of ${item.ref}`"
            :aria-invalid="pointsInvalid"
            class="min-w-[2ch] border-0 bg-transparent p-0 text-right text-xs font-semibold text-text [field-sizing:content] outline-none placeholder:font-normal placeholder:text-text-muted"
            data-testid="row-estimate"
            @change="commitPoints"
            @keydown.enter="($event.target as HTMLInputElement).blur()"
          />
          <span v-if="points.value.value !== null" class="text-text-muted">{{
            points.value.value === 1 ? 'pt' : 'pts'
          }}</span>
        </label>
        <SaveStatus
          :state="pointsInvalid ? 'failed' : points.state.value"
          class="w-3"
          data-testid="row-estimate-status"
        />
      </span>

      <span class="flex items-center gap-1">
        <button
          type="button"
          class="inline-flex h-6 min-w-14 cursor-pointer items-center justify-center gap-1 rounded-full border px-2 text-xs tabular-nums transition-colors hover:border-border-strong disabled:cursor-wait"
          :class="
            approvedByMe
              ? 'border-accent bg-accent-soft text-accent-text'
              : 'border-transparent bg-transparent text-text-secondary'
          "
          :aria-pressed="approvedByMe"
          :aria-label="`${approvedByMe ? 'Withdraw my approval of' : 'Approve'} ${item.ref}: ${approvalsTitle}`"
          :title="`${approvalsTitle}. Click to ${approvedByMe ? 'withdraw your 👍' : 'approve'}.`"
          :disabled="approving === 'saving'"
          data-testid="row-approvals"
          @click="toggleApproval"
        >
          👍 {{ approvals }}
        </button>
        <SaveStatus :state="approving" class="w-3" data-testid="row-approvals-status" />
      </span>

      <span class="inline-flex w-6 justify-center" data-testid="row-assignee">
        <UserAvatar v-if="item.assignee" :user="item.assignee" :size="24" />
      </span>
    </div>
  </li>
</template>
