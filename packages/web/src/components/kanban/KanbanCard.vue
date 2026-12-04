<script setup lang="ts">
import { computed, ref, shallowRef } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import { useRepoNames } from '../../composables/useRepoNames.js';
import { isBlank } from '../../markdown/dod.js';
import { repoKey, rowState, taskParam, taskRoute } from '../backlog/backlog.js';
import { taskEndpoint } from '../task/task.js';
import AppButton from '../ui/AppButton.vue';
import AppDialog from '../ui/AppDialog.vue';
import AppPill from '../ui/AppPill.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import SaveStatus from '../ui/SaveStatus.vue';
import UserAvatar from '../ui/UserAvatar.vue';
import { COLUMNS, columnOf, type ColumnKey, type KanbanItem } from './kanban.js';

/**
 * One card of the Kanban. Every card has the same height. The band on the left tells the state of
 * an open task, as on the backlog (red blocked, yellow needs attention, blue in progress, green
 * Ready). An open card is dragged to another column to start it, move it back to To do or mark
 * it done (the board does the write). Its "Move to…" menu does the same from the keyboard or a
 * touch screen, where drag and drop is not available: it emits `move` with the column. The button of the card blocks the task (with a reason) or
 * unblocks it. While a write runs, the card shows a spinner. The whole card opens the task. A
 * write emits `updated`, a refusal `failed`. The Definition of Done is never shown.
 */
const props = defineProps<{
  item: KanbanItem;
  /** A move of this card is being written. */
  pending?: boolean;
}>();
const emit = defineEmits<{
  updated: [ref: string];
  failed: [ref: string, error: ApiError];
  move: [ref: string, to: ColumnKey];
}>();

const router = useRouter();
const { send, loading } = useApi();
const { repoLabelOr } = useRepoNames();

const open = computed(() => props.item.status === 'todo' || props.item.status === 'in-progress');
const busy = computed(() => props.pending === true || loading.value);
const state = computed(() => rowState(props.item));

const STRIPES: Record<ReturnType<typeof rowState>['state'], string> = {
  blocked: 'bg-danger',
  attention: 'bg-warning',
  'in-progress': 'bg-accent',
  ready: 'bg-success',
  none: 'bg-transparent',
};

const param = () => taskParam(props.item);

/** The columns an open card can move to: every column but its own. */
const targets = computed(() =>
  COLUMNS.filter((column) => column.key !== columnOf(props.item.status)),
);

function onMoveChange(event: Event): void {
  const select = event.target as HTMLSelectElement;
  const to = targets.value.find((column) => column.key === select.value);
  // The menu always shows its prompt: the card itself says where it went.
  select.value = '';
  if (to !== undefined) emit('move', props.item.ref, to.key);
}

function onDragStart(event: DragEvent): void {
  event.dataTransfer?.setData('text/plain', props.item.ref);
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
}

/** A click on the card opens the task, unless it lands on a control. */
function onCardClick(event: MouseEvent): void {
  const target = event.target as Element | null;
  if (target?.closest('a, button, input, select, textarea, label') != null) return;
  void router.push(taskRoute(props.item.ref));
}

async function unblock(): Promise<void> {
  try {
    await send((api) => taskEndpoint(api).unblock.$post({ param: param() }));
    emit('updated', props.item.ref);
  } catch (error) {
    emit('failed', props.item.ref, ApiError.from(error));
  }
}

// Block, with its reason.
const blockOpen = ref(false);
const blockReason = ref('');
const blockError = shallowRef<ApiError | null>(null);

function openBlock(): void {
  blockReason.value = '';
  blockError.value = null;
  blockOpen.value = true;
}

async function block(): Promise<void> {
  // Enter in the reason field submits the form even while the Block button is disabled.
  if (loading.value || isBlank(blockReason.value)) return;
  const reason = blockReason.value;
  blockError.value = null;
  try {
    await send((api) => taskEndpoint(api).block.$post({ param: param(), json: { reason } }));
  } catch (failure) {
    blockError.value = ApiError.from(failure);
    return;
  }
  blockOpen.value = false;
  emit('updated', props.item.ref);
}

function closeBlock(): void {
  blockOpen.value = false;
  // A refusal may come from a board that changed on the forge: let the board read it again.
  if (blockError.value !== null) emit('failed', props.item.ref, blockError.value);
}
</script>

<template>
  <li
    class="relative flex h-30 cursor-pointer flex-col gap-1.5 overflow-hidden rounded-card border border-border bg-surface py-2.5 pr-3 pl-4 transition-[colors,opacity] hover:border-border-strong"
    :class="busy ? 'opacity-70' : ''"
    :draggable="open && !busy"
    data-testid="kanban-card"
    :data-ref="item.ref"
    :data-status="item.status"
    :data-blocked="item.blocked ? 'true' : 'false'"
    :data-state="state.state"
    :aria-busy="busy"
    @dragstart="onDragStart"
    @click="onCardClick"
  >
    <span
      v-if="open"
      class="absolute inset-y-0 left-0 w-1"
      :class="STRIPES[state.state]"
      :title="state.label"
      aria-hidden="true"
      data-testid="card-state"
    />
    <span class="sr-only" data-testid="card-state-label">{{ state.label }}</span>

    <div class="flex min-h-6 items-center gap-1.5">
      <span class="min-w-0 flex-1 truncate text-[11px] text-text-muted">
        <span data-testid="card-repo">{{ repoLabelOr(item.repo, repoKey(item.repo)) }}</span>
        <span data-testid="card-number"> #{{ item.number }}</span>
      </span>
      <SaveStatus :state="busy ? 'saving' : 'idle'" data-testid="card-status" />
      <select
        v-if="open"
        class="min-h-6 max-w-28 rounded-control border border-border-strong bg-surface px-1.5 text-[11px] text-text"
        :disabled="busy"
        :aria-label="`Move ${item.ref} to another column`"
        data-testid="card-move"
        @change="onMoveChange"
      >
        <option value="" disabled selected>Move to…</option>
        <option
          v-for="column in targets"
          :key="column.key"
          :value="column.key"
          :data-testid="`card-move-${column.key}`"
        >
          {{ column.title }}
        </option>
      </select>
      <AppButton
        v-if="item.blocked"
        size="sm"
        variant="danger"
        icon="lock"
        :disabled="busy"
        :aria-label="`Unblock ${item.ref}`"
        data-testid="card-unblock"
        @click="unblock"
        >Unblock</AppButton
      >
      <AppButton
        v-else-if="open"
        size="sm"
        variant="ghost"
        icon="lock"
        :disabled="busy"
        :aria-label="`Block ${item.ref}`"
        data-testid="card-block"
        @click="openBlock"
        >Block</AppButton
      >
    </div>

    <RouterLink
      :to="taskRoute(item.ref)"
      class="line-clamp-2 text-sm leading-snug font-semibold no-underline hover:underline"
      :class="open ? 'text-text' : 'text-text-secondary'"
      :draggable="false"
      data-testid="card-title"
      >{{ item.title }}</RouterLink
    >

    <div class="mt-auto flex items-center gap-1.5 text-[11px] text-text-muted">
      <AppPill v-if="item.type !== null" tone="violet" data-testid="card-type">{{
        item.type
      }}</AppPill>
      <AppPill v-else tone="neutral" data-testid="card-type">No type</AppPill>
      <AppPill v-if="item.status === 'abandoned'" tone="neutral" data-testid="card-abandoned"
        >Abandoned</AppPill
      >
      <AppPill v-if="item.paused" tone="warning" data-testid="card-paused">Paused</AppPill>
      <AppPill v-if="!item.planned" tone="orange" data-testid="card-not-planned"
        >Not planned</AppPill
      >
      <span class="flex-1" />
      <span class="font-medium text-text-secondary" title="Story points" data-testid="card-estimate"
        ><template v-if="item.estimate !== null"
          >{{ item.estimate }} {{ item.estimate === 1 ? 'pt' : 'pts' }}</template
        ><template v-else>-</template></span
      >
      <span
        class="inline-flex w-5.5 justify-center"
        data-testid="card-assignee"
        :data-login="item.assignee?.login"
      >
        <UserAvatar v-if="item.assignee" :user="item.assignee" :size="22" />
      </span>
    </div>

    <AppDialog
      :open="blockOpen"
      :title="`Block ${item.ref}?`"
      :dismissible="!loading"
      @close="closeBlock"
    >
      <form class="flex flex-col gap-2" @submit.prevent="block">
        <p class="m-0 text-[13px] text-text-secondary">
          KanbAI posts the reason as a comment and adds the blocked label.
        </p>
        <label class="flex flex-col gap-1 text-[13px] font-medium">
          Reason (required)
          <input
            v-model="blockReason"
            type="text"
            autofocus
            class="min-h-8 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] font-normal text-text"
            data-testid="block-reason"
          />
        </label>
        <ErrorBanner v-if="blockError" :error="blockError" />
      </form>
      <template #actions>
        <AppButton :disabled="loading" data-testid="block-cancel" @click="closeBlock"
          >Cancel</AppButton
        >
        <AppButton
          variant="primary"
          :disabled="loading || isBlank(blockReason)"
          data-testid="block-confirm"
          @click="block"
          >Block</AppButton
        >
      </template>
    </AppDialog>
  </li>
</template>
