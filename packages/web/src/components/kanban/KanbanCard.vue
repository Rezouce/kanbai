<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, useId, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { z } from 'zod';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import { isBlank } from '../../markdown/dod.js';
import { repoKey, taskParam, taskRoute } from '../backlog/backlog.js';
import { taskEndpoint } from '../task/task.js';
import AppButton from '../ui/AppButton.vue';
import AppDialog from '../ui/AppDialog.vue';
import AppIcon from '../ui/AppIcon.vue';
import AppPill from '../ui/AppPill.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import UserAvatar from '../ui/UserAvatar.vue';
import type { KanbanItem } from './kanban.js';

/**
 * One card of the Kanban (v1 `KanbanView` card), and its actions menu: Start, Back to To do,
 * Mark done, Block, Unblock, open the detail. The forge is the authority: the actions offered
 * follow the status, and the server's refusals are shown as they come. A write emits `updated`
 * with what to tell the user, or `failed` with the refusal. Block and Take over show their refusals
 * in their dialog, and emit `stale` when it closes: the board may no longer match the forge. Each
 * event names the task, so that the board can give the focus back to its card after reading it
 * again. The Definition of Done is never shown.
 */
const props = defineProps<{ item: KanbanItem }>();
const emit = defineEmits<{
  updated: [ref: string, message: string];
  failed: [ref: string, error: ApiError];
  stale: [ref: string];
}>();

const router = useRouter();
const { send, loading } = useApi();
const menuId = useId();
const menuOpen = ref(false);
const root = ref<HTMLElement | null>(null);
const menu = ref<HTMLElement | null>(null);

const open = computed(() => props.item.status === 'todo' || props.item.status === 'in-progress');
/** A blocked task never shows Ready, even when its labels say so. */
const showReady = computed(() => props.item.ready && !props.item.blocked);

function onDocumentPointerDown(event: PointerEvent): void {
  if (root.value !== null && !root.value.contains(event.target as Node)) menuOpen.value = false;
}

watch(menuOpen, async (isOpen) => {
  if (isOpen) {
    document.addEventListener('pointerdown', onDocumentPointerDown);
    await nextTick();
    menu.value?.querySelector<HTMLElement>('[role="menuitem"]')?.focus();
  } else {
    document.removeEventListener('pointerdown', onDocumentPointerDown);
  }
});
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocumentPointerDown));

function closeMenu(): void {
  menuOpen.value = false;
  root.value?.querySelector<HTMLElement>('[data-testid="card-menu-button"]')?.focus();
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
  const items = [...(menu.value?.querySelectorAll<HTMLElement>('[role="menuitem"]') ?? [])];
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
    emit('updated', props.item.ref, message);
  } catch (error) {
    emit('failed', props.item.ref, ApiError.from(error));
  }
}

const param = () => taskParam(props.item);

// Start, and taking over a task assigned to someone else.
const assigneesSchema = z.object({ assignees: z.array(z.object({ login: z.string() })) });
/** Logins the task is assigned to, when starting it would take it over. */
const takeOverFrom = ref<readonly string[] | null>(null);
const takeOverError = shallowRef<ApiError | null>(null);
/** A dialog got a refusal: the board is read again when it closes. */
let refused = false;

async function start(): Promise<void> {
  closeMenu();
  try {
    await send((api) => taskEndpoint(api).start.$post({ param: param(), json: {} }));
    emit('updated', props.item.ref, `${props.item.ref} started.`);
  } catch (failure) {
    const error = ApiError.from(failure);
    if (error.code !== 'assigned-to-someone-else')
      return void emit('failed', props.item.ref, error);
    // Assigned on the forge since the board was read.
    refused = true;
    const details = assigneesSchema.safeParse(error.details);
    takeOverError.value = null;
    takeOverFrom.value = details.success ? details.data.assignees.map((a) => a.login) : [];
  }
}

async function takeOver(): Promise<void> {
  takeOverError.value = null;
  try {
    await send((api) =>
      taskEndpoint(api).start.$post({ param: param(), json: { takeOver: true } }),
    );
  } catch (failure) {
    takeOverError.value = ApiError.from(failure);
    refused = true;
    return;
  }
  takeOverFrom.value = null;
  refused = false;
  emit('updated', props.item.ref, `${props.item.ref} started.`);
}

function closeTakeOver(): void {
  takeOverFrom.value = null;
  closedAfterRefusal();
}

function closedAfterRefusal(): void {
  if (!refused) return;
  refused = false;
  emit('stale', props.item.ref);
}

const takeOverNames = computed(() => {
  const logins = takeOverFrom.value ?? [];
  return logins.length === 0 ? 'someone else' : logins.join(', ');
});

// Block, with its reason.
const blockOpen = ref(false);
const blockReason = ref('');
const blockError = shallowRef<ApiError | null>(null);

function openBlock(): void {
  closeMenu();
  blockReason.value = '';
  blockError.value = null;
  blockOpen.value = true;
}

async function block(): Promise<void> {
  if (isBlank(blockReason.value)) return;
  const reason = blockReason.value;
  blockError.value = null;
  try {
    await send((api) => taskEndpoint(api).block.$post({ param: param(), json: { reason } }));
  } catch (failure) {
    blockError.value = ApiError.from(failure);
    refused = true;
    return;
  }
  blockOpen.value = false;
  refused = false;
  emit('updated', props.item.ref, `${props.item.ref} blocked.`);
}

function closeBlock(): void {
  blockOpen.value = false;
  closedAfterRefusal();
}

function openDetail(): void {
  menuOpen.value = false;
  void router.push(taskRoute(props.item.ref));
}

const menuItemClass =
  'flex w-full cursor-pointer items-center gap-2 rounded-control border-0 bg-transparent px-2 py-1 text-left text-[13px] whitespace-nowrap text-text no-underline hover:bg-surface-hover focus-visible:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-50';
</script>

<template>
  <li
    ref="root"
    class="relative flex flex-col gap-2 rounded-card border px-3 pt-3 pb-2.5 transition-colors"
    :class="
      item.blocked
        ? 'border-danger-border border-l-4 border-l-danger bg-danger-soft'
        : item.status === 'done' || item.status === 'abandoned'
          ? 'border-border bg-transparent hover:border-border-strong'
          : 'border-border bg-surface hover:border-border-strong'
    "
    data-testid="kanban-card"
    :data-ref="item.ref"
    :data-status="item.status"
    :data-blocked="item.blocked ? 'true' : 'false'"
  >
    <div class="flex min-h-5.5 items-center gap-1.5">
      <AppPill v-if="item.blocked" tone="danger" data-testid="card-blocked"
        ><AppIcon name="lock" :size="12" />Blocked</AppPill
      >
      <span class="min-w-0 flex-1 truncate text-[11px] text-text-muted">
        <span data-testid="card-repo">{{ repoKey(item.repo) }}</span>
        <span data-testid="card-number"> #{{ item.number }}</span>
      </span>
      <AppPill v-if="showReady" tone="success" data-testid="card-ready"
        ><AppIcon name="check" :size="12" />Ready</AppPill
      >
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
          data-testid="card-menu-button"
          @click="menuOpen = !menuOpen"
        />
        <div
          v-if="menuOpen"
          :id="menuId"
          ref="menu"
          role="menu"
          :aria-label="`Actions of ${item.ref}`"
          class="absolute top-full right-0 z-30 mt-1 flex min-w-44 flex-col gap-0.5 rounded-card border border-border bg-surface p-1.5 shadow-popover"
          data-testid="card-menu"
          @keydown="onMenuKeydown"
        >
          <button
            v-if="item.status === 'todo'"
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-start"
            @click="start"
          >
            <AppIcon name="play" /> Start
          </button>
          <button
            v-if="item.status === 'in-progress'"
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-todo"
            @click="
              write(
                (api) => taskEndpoint(api).todo.$post({ param: param() }),
                `${item.ref} moved back to To do.`,
              )
            "
          >
            <AppIcon name="restore" /> Back to To do
          </button>
          <button
            v-if="open"
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-done"
            @click="
              write(
                (api) => taskEndpoint(api).done.$post({ param: param() }),
                `${item.ref} marked done.`,
              )
            "
          >
            <AppIcon name="check" /> Mark done
          </button>
          <button
            v-if="item.blocked"
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-unblock"
            @click="
              write(
                (api) => taskEndpoint(api).unblock.$post({ param: param() }),
                `${item.ref} unblocked.`,
              )
            "
          >
            <AppIcon name="lock" /> Unblock
          </button>
          <button
            v-else-if="open"
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-block"
            @click="openBlock"
          >
            <AppIcon name="lock" /> Block…
          </button>
          <hr v-if="open || item.blocked" class="my-1 border-0 border-t border-border" />
          <button
            type="button"
            role="menuitem"
            tabindex="-1"
            :class="menuItemClass"
            data-testid="menu-open"
            @click="openDetail"
          >
            <AppIcon name="external" /> Open the task
          </button>
        </div>
      </div>
    </div>

    <RouterLink
      :to="taskRoute(item.ref)"
      class="text-sm leading-snug font-semibold no-underline hover:underline"
      :class="
        item.status === 'todo' || item.status === 'in-progress'
          ? 'text-text'
          : 'text-text-secondary'
      "
      data-testid="card-title"
      >{{ item.title }}</RouterLink
    >

    <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-text-muted">
      <AppPill v-if="item.type !== null" tone="violet" data-testid="card-type">{{
        item.type
      }}</AppPill>
      <AppPill v-else tone="neutral" data-testid="card-type">No type</AppPill>
      <AppPill v-if="item.status === 'abandoned'" tone="neutral" data-testid="card-abandoned"
        >Abandoned</AppPill
      >
      <AppPill v-if="!item.planned" tone="orange" data-testid="card-not-planned"
        >Not planned</AppPill
      >
      <span class="flex-1" />
      <span class="font-medium text-text-secondary" title="Story points" data-testid="card-estimate"
        ><template v-if="item.estimate !== null"
          >{{ item.estimate }} {{ item.estimate === 1 ? 'pt' : 'pts' }}</template
        ><template v-else>-</template></span
      >
      <span v-if="item.assignee" data-testid="card-assignee" :data-login="item.assignee.login">
        <UserAvatar :user="item.assignee" :size="22" />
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
          <textarea
            v-model="blockReason"
            rows="3"
            autofocus
            class="rounded-control border border-border-strong bg-surface px-2.5 py-1.5 text-[13px] font-normal text-text"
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

    <AppDialog
      :open="takeOverFrom !== null"
      :title="`Take over ${item.ref}?`"
      :dismissible="!loading"
      @close="closeTakeOver"
    >
      <p class="m-0 text-[13px] text-text-secondary" data-testid="take-over-message">
        {{ item.ref }} is assigned to {{ takeOverNames }}. Starting it assigns it to you instead.
      </p>
      <ErrorBanner v-if="takeOverError" :error="takeOverError" />
      <template #actions>
        <AppButton :disabled="loading" data-testid="take-over-cancel" @click="closeTakeOver">
          Cancel
        </AppButton>
        <AppButton
          variant="primary"
          :disabled="loading"
          data-testid="take-over-confirm"
          @click="takeOver"
        >
          Take over and start
        </AppButton>
      </template>
    </AppDialog>
  </li>
</template>
