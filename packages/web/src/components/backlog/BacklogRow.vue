<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import AppButton from '../ui/AppButton.vue';
import AppDialog from '../ui/AppDialog.vue';
import AppIcon from '../ui/AppIcon.vue';
import AppPill from '../ui/AppPill.vue';
import UserAvatar from '../ui/UserAvatar.vue';
import { sprintTitle, taskBody } from '../sprint/sprint.js';
import {
  PRIORITIES,
  parseStoryPoints,
  priorityOf,
  repoKey,
  statusOf,
  taskParam,
  taskRoute,
  type BacklogItem,
  type Priority,
} from './backlog.js';

/**
 * One task of the backlog (v1 `BacklogView` row, without drag and drop), and its actions menu:
 * set the priority, the type (from the repository's rules), the story points, add the task to the
 * active sprint (when one is active and the task is not in it yet), open on the forge.
 * A write emits `updated` with what to tell the user, or `failed` with the refusal.
 */
const props = defineProps<{
  item: BacklogItem;
  /** Type keys of the task's repository, empty when its rules are not known. */
  types: readonly string[];
  /** Number of the active sprint, null when none. */
  activeSprint?: number | null;
}>();
const emit = defineEmits<{ updated: [message: string]; failed: [error: ApiError] }>();

const { send, loading } = useApi();
const menuId = useId();
const menuOpen = ref(false);
const root = ref<HTMLElement | null>(null);
const menu = ref<HTMLElement | null>(null);

const priority = computed(() => priorityOf(props.item.priority));
const status = computed(() => statusOf(props.item.status));
const needsAttention = computed(() => props.item.anomalies.length > 0);
const anomaliesText = computed(() => props.item.anomalies.map((a) => a.message).join('\n'));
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

function onDocumentPointerDown(event: PointerEvent): void {
  if (root.value !== null && !root.value.contains(event.target as Node)) menuOpen.value = false;
}

watch(menuOpen, async (open) => {
  if (open) {
    document.addEventListener('pointerdown', onDocumentPointerDown);
    await nextTick();
    menu.value?.querySelector<HTMLElement>('[role^="menuitem"]')?.focus();
  } else {
    document.removeEventListener('pointerdown', onDocumentPointerDown);
  }
});
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocumentPointerDown));

function closeMenu(): void {
  menuOpen.value = false;
  root.value?.querySelector<HTMLElement>('[data-testid="row-menu-button"]')?.focus();
}

/** Up and down arrows move between the items of the open menu. */
function onMenuKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' || event.key === 'Tab') {
    if (event.key === 'Escape') event.preventDefault();
    closeMenu();
    return;
  }
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  const items = [...(menu.value?.querySelectorAll<HTMLElement>('[role^="menuitem"]') ?? [])];
  const index = items.indexOf(document.activeElement as HTMLElement);
  const next =
    event.key === 'Home'
      ? 0
      : event.key === 'End'
        ? items.length - 1
        : (index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
  items[next]?.focus();
}

async function write(request: Parameters<typeof send>[0], message: string): Promise<void> {
  closeMenu();
  try {
    await send(request);
    emit('updated', message);
  } catch (error) {
    emit('failed', ApiError.from(error));
  }
}

function setPriority(value: Priority): void {
  if (value === props.item.priority) return void closeMenu();
  void write(
    (api) =>
      api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}'].priority.$put({
        param: taskParam(props.item),
        json: { priority: value },
      }),
    `${props.item.ref}: priority set to ${priorityOf(value).label}.`,
  );
}

function setType(value: string): void {
  if (value === props.item.type) return void closeMenu();
  void write(
    (api) =>
      api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}'].type.$put({
        param: taskParam(props.item),
        json: { type: value },
      }),
    `${props.item.ref}: type set to ${value}.`,
  );
}

/** Offered when a sprint is active and the task is not attached to its milestone already. */
const canAddToSprint = computed(
  () =>
    props.activeSprint !== null &&
    props.activeSprint !== undefined &&
    props.item.milestone !== sprintTitle(props.activeSprint),
);

function addToSprint(): void {
  const sprint = props.activeSprint;
  if (sprint === null || sprint === undefined) return;
  void write(
    (api) => api.api.sprints.active.tasks.$post({ json: taskBody(props.item) }),
    `${props.item.ref} added to ${sprintTitle(sprint)}, as Not planned.`,
  );
}

// Story points dialog.
const pointsOpen = ref(false);
const pointsText = ref('');
const pointsError = shallowRef<string | null>(null);

function openPoints(): void {
  // Focus goes back to the menu button first, so the dialog gives it back there on close.
  closeMenu();
  pointsText.value = props.item.estimate === null ? '' : String(props.item.estimate);
  pointsError.value = null;
  pointsOpen.value = true;
}

async function savePoints(remove = false): Promise<void> {
  const parsed = remove ? null : parseStoryPoints(pointsText.value);
  if (!remove && parsed === null) {
    pointsError.value = 'Enter a number of story points, 0 or more.';
    return;
  }
  const storyPoints = parsed ?? null;
  pointsError.value = null;
  try {
    await send((api) =>
      api.api.tasks[':host'][':path{.+}'][':number{[1-9][0-9]*}']['story-points'].$put({
        param: taskParam(props.item),
        json: { storyPoints },
      }),
    );
  } catch (error) {
    pointsError.value = ApiError.from(error).message;
    return;
  }
  pointsOpen.value = false;
  emit(
    'updated',
    storyPoints === null
      ? `${props.item.ref}: estimate removed.`
      : `${props.item.ref}: estimate set to ${String(storyPoints)} SP.`,
  );
}

const menuItemClass =
  'flex w-full cursor-pointer items-center gap-2 rounded-control border-0 bg-transparent px-2 py-1 text-left text-[13px] whitespace-nowrap text-text no-underline hover:bg-surface-hover focus-visible:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-50';
</script>

<template>
  <li
    ref="root"
    class="relative flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-card border bg-surface px-3 py-2.5 transition-colors hover:border-border-strong"
    :class="item.blocked ? 'border-danger-border' : 'border-border'"
    data-testid="backlog-row"
    :data-ref="item.ref"
  >
    <AppPill
      :tone="priority.tone"
      class="w-16 justify-center"
      data-testid="row-priority"
      :data-priority="item.priority"
      >{{ priority.label }}</AppPill
    >

    <div class="flex min-w-48 flex-1 flex-col">
      <RouterLink
        :to="taskRoute(item.ref)"
        class="truncate font-semibold text-text no-underline hover:underline"
        data-testid="row-title"
        >{{ item.title }}</RouterLink
      >
      <span class="text-[11px] text-text-muted">
        <span data-testid="row-repo">{{ repoKey(item.repo) }}</span>
        <span data-testid="row-number"> #{{ item.number }}</span>
      </span>
    </div>

    <div class="flex flex-wrap items-center gap-1">
      <AppPill v-if="item.type !== null" tone="violet" data-testid="row-type">{{
        item.type
      }}</AppPill>
      <AppPill v-else tone="neutral" data-testid="row-type">No type</AppPill>
      <AppPill :tone="status.tone" data-testid="row-status" :data-status="item.status">{{
        status.label
      }}</AppPill>
      <AppPill v-if="item.ready" tone="success" data-testid="badge-ready">Ready</AppPill>
      <AppPill v-if="item.blocked" tone="danger" data-testid="badge-blocked">Blocked</AppPill>
      <AppPill
        v-if="needsAttention"
        tone="warning"
        tabindex="0"
        :title="anomaliesText"
        :aria-label="`Needs attention: ${anomaliesText}`"
        data-testid="badge-attention"
        ><AppIcon name="alert" :size="12" />Needs attention</AppPill
      >
    </div>

    <div class="ml-auto flex items-center gap-3">
      <span
        class="w-14 text-center text-xs font-semibold text-text-secondary"
        title="Story points"
        data-testid="row-estimate"
      >
        <template v-if="item.estimate !== null"
          >{{ item.estimate }}
          <span class="font-normal text-text-muted">{{
            item.estimate === 1 ? 'pt' : 'pts'
          }}</span></template
        >
        <span v-else class="font-normal text-text-muted">-</span>
      </span>

      <span
        class="w-12 text-center text-xs text-text-secondary tabular-nums"
        :title="approvalsTitle"
        data-testid="row-approvals"
        >👍 {{ approvals }}</span
      >

      <span class="inline-flex w-6 justify-center" data-testid="row-assignee">
        <UserAvatar v-if="item.assignee" :user="item.assignee" :size="24" />
      </span>

      <div class="relative">
        <AppButton
          variant="ghost"
          size="sm"
          icon="dots"
          :aria-label="`Actions of ${item.ref}`"
          aria-haspopup="menu"
          :aria-expanded="menuOpen"
          :aria-controls="menuOpen ? menuId : undefined"
          :disabled="loading"
          data-testid="row-menu-button"
          @click="menuOpen = !menuOpen"
        />
        <div
          v-if="menuOpen"
          :id="menuId"
          ref="menu"
          role="menu"
          :aria-label="`Actions of ${item.ref}`"
          class="absolute top-full right-0 z-30 mt-1 flex min-w-52 flex-col gap-0.5 rounded-card border border-border bg-surface p-1.5 shadow-popover"
          data-testid="row-menu"
          @keydown="onMenuKeydown"
        >
          <p
            class="m-0 px-2 pt-1 text-[11px] font-semibold tracking-wider text-text-muted uppercase"
          >
            Priority
          </p>
          <button
            v-for="choice in PRIORITIES"
            :key="choice.value"
            type="button"
            role="menuitemradio"
            tabindex="-1"
            :aria-checked="item.priority === choice.value"
            :class="menuItemClass"
            data-testid="menu-priority"
            :data-value="choice.value"
            @click="setPriority(choice.value)"
          >
            <AppIcon name="check" :class="item.priority === choice.value ? '' : 'invisible'" />
            {{ choice.label }}
          </button>
          <p
            class="m-0 px-2 pt-1 text-[11px] font-semibold tracking-wider text-text-muted uppercase"
          >
            Type
          </p>
          <p v-if="types.length === 0" class="m-0 px-2 py-1 text-xs text-text-muted">
            The rules of this repository cannot be read.
          </p>
          <button
            v-for="type in types"
            :key="type"
            type="button"
            role="menuitemradio"
            tabindex="-1"
            :aria-checked="item.type === type"
            :class="menuItemClass"
            data-testid="menu-type"
            :data-value="type"
            @click="setType(type)"
          >
            <AppIcon name="check" :class="item.type === type ? '' : 'invisible'" />
            {{ type }}
          </button>
          <hr class="my-1 border-0 border-t border-border" />
          <button
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-story-points"
            @click="openPoints"
          >
            <AppIcon name="edit" /> Set story points…
          </button>
          <button
            v-if="canAddToSprint && activeSprint"
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-add-to-sprint"
            @click="addToSprint"
          >
            <AppIcon name="sprints" /> Add to active sprint ({{ sprintTitle(activeSprint) }})
          </button>
          <a
            :href="item.url"
            target="_blank"
            rel="noopener noreferrer"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-open-forge"
            @click="menuOpen = false"
          >
            <AppIcon name="external" /> Open on
            {{ item.repo.forge === 'gitlab' ? 'GitLab' : 'GitHub' }}
          </a>
        </div>
      </div>
    </div>

    <AppDialog
      :open="pointsOpen"
      :title="`Story points of ${item.ref}`"
      @close="pointsOpen = false"
    >
      <form class="flex flex-col gap-2" data-testid="points-form" @submit.prevent="savePoints()">
        <label class="flex flex-col gap-1 text-[13px] text-text-secondary">
          Estimate (story points)
          <input
            v-model="pointsText"
            type="text"
            inputmode="decimal"
            autofocus
            class="min-h-8 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] text-text"
            data-testid="points-input"
          />
        </label>
        <p
          v-if="pointsError"
          role="alert"
          class="m-0 text-[13px] text-danger-text"
          data-testid="points-error"
        >
          {{ pointsError }}
        </p>
        <div class="mt-1 flex flex-wrap justify-end gap-2">
          <AppButton
            v-if="item.estimate !== null"
            variant="danger"
            :disabled="loading"
            data-testid="points-remove"
            @click="savePoints(true)"
            >Remove estimate</AppButton
          >
          <AppButton data-testid="points-cancel" @click="pointsOpen = false">Cancel</AppButton>
          <AppButton type="submit" variant="primary" :disabled="loading" data-testid="points-save"
            >Save</AppButton
          >
        </div>
      </form>
    </AppDialog>
  </li>
</template>
