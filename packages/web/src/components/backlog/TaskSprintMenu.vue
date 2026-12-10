<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import AppButton from '../ui/AppButton.vue';
import AppDialog from '../ui/AppDialog.vue';
import AppIcon from '../ui/AppIcon.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import type { BacklogItem } from './backlog.js';
import { sprintActions, type SprintAction } from './sprint-actions.js';

/**
 * The sprint menu of a backlog task, opened at `position` (a right click on the row, or its
 * menu button): add the task to the active sprint or remove it, add it to the next sprint or
 * remove it. Each entry asks for confirmation first; the request runs on confirmation, and a
 * refusal stays in the confirmation. The focus goes to the first entry when the menu opens; the
 * arrow keys move between the entries; Escape and Tab close the menu and give the focus back to
 * where it was. A click elsewhere, a scroll or a resize close it too.
 */
const props = defineProps<{
  /** The task whose menu is open, null when it is closed. */
  item: BacklogItem | null;
  /** Viewport coordinates of the menu's top left corner. */
  position: { readonly x: number; readonly y: number } | null;
  /** Name of the active sprint, null when none is active. */
  activeSprintName: string | null;
}>();
const emit = defineEmits<{ close: []; done: [message: string] }>();

const { send } = useApi();

const actions = computed(() =>
  props.item === null ? [] : sprintActions(props.item, props.activeSprintName),
);
const open = computed(() => props.item !== null && props.position !== null);

const menu = ref<HTMLElement | null>(null);
/** The menu kept inside the viewport, once measured. */
const placed = ref<{ left: number; top: number } | null>(null);

const MARGIN = 8;
/** What had the focus when the menu opened (the menu button), given it back on Escape or Tab. */
let returnFocus: HTMLElement | null = null;

async function place(): Promise<void> {
  placed.value = null;
  if (!open.value || props.position === null) return;
  await nextTick();
  const element = menu.value;
  if (element === null) return;
  const { width, height } = element.getBoundingClientRect();
  placed.value = {
    left: Math.max(MARGIN, Math.min(props.position.x, window.innerWidth - width - MARGIN)),
    top: Math.max(MARGIN, Math.min(props.position.y, window.innerHeight - height - MARGIN)),
  };
  // Hidden until placed, and a browser does not focus a hidden element: focus once shown.
  await nextTick();
  element.querySelector<HTMLElement>('[role="menuitem"]:not([disabled])')?.focus();
}

function close(): void {
  if (open.value) emit('close');
}

/** Closes the menu and gives the focus back to what had it before. */
function closeAndReturn(): void {
  const target = returnFocus;
  close();
  target?.focus();
}

function onPointerDown(event: Event): void {
  if (menu.value !== null && !menu.value.contains(event.target as Node)) close();
}

function listen(on: boolean): void {
  const method = on ? 'addEventListener' : 'removeEventListener';
  document[method]('pointerdown', onPointerDown, true);
  window[method]('scroll', close, true);
  window[method]('resize', close);
}

watch(
  () => [props.item, props.position] as const,
  () => {
    listen(open.value);
    if (open.value) returnFocus = document.activeElement as HTMLElement | null;
    void place();
  },
);
onBeforeUnmount(() => listen(false));

/** Arrow keys move between the entries, Escape and Tab close the menu. */
function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' || event.key === 'Tab') {
    event.preventDefault();
    closeAndReturn();
    return;
  }
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
  event.preventDefault();
  const entries = [
    ...(menu.value?.querySelectorAll<HTMLElement>('[role="menuitem"]:not([disabled])') ?? []),
  ];
  const index = entries.indexOf(document.activeElement as HTMLElement);
  const next = event.key === 'ArrowDown' ? index + 1 : index - 1;
  entries[(next + entries.length) % entries.length]?.focus();
}

// ---------------------------------------------------------------------------------------------
// Confirmation

const confirming = shallowRef<{ action: SprintAction; item: BacklogItem } | null>(null);
const pending = ref(false);
const error = shallowRef<ApiError | null>(null);

function choose(action: SprintAction): void {
  if (props.item === null || action.disabledReason !== null) return;
  confirming.value = { action, item: props.item };
  error.value = null;
  close();
}

function cancel(): void {
  if (!pending.value) confirming.value = null;
}

async function confirm(): Promise<void> {
  const current = confirming.value;
  if (current === null || pending.value) return;
  const { action, item } = current;
  const json = { repo: { host: item.repo.host, path: item.repo.path }, number: item.number };
  pending.value = true;
  error.value = null;
  try {
    switch (action.key) {
      case 'add-active':
        await send((api) => api.api.sprints.active.tasks.$post({ json }));
        break;
      case 'remove-active':
        await send((api) => api.api.sprints.active.tasks.$delete({ json }));
        break;
      case 'add-next':
        await send((api) => api.api.sprints.next.tasks.$post({ json }));
        break;
      case 'remove-next':
        await send((api) => api.api.sprints.next.tasks.$delete({ json }));
        break;
    }
    confirming.value = null;
    emit('done', action.done);
  } catch (failure) {
    error.value = ApiError.from(failure);
  } finally {
    pending.value = false;
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open && actions.length > 0"
      ref="menu"
      role="menu"
      :aria-label="`Sprint of ${item?.ref ?? ''}`"
      class="fixed z-40 flex min-w-56 flex-col gap-0.5 rounded-card border border-border bg-surface p-1 shadow-popover"
      :style="
        placed === null
          ? { left: `${position?.x ?? 0}px`, top: `${position?.y ?? 0}px`, visibility: 'hidden' }
          : { left: `${placed.left}px`, top: `${placed.top}px` }
      "
      data-testid="sprint-menu"
      @keydown="onKeydown"
    >
      <button
        v-for="action in actions"
        :key="action.key"
        type="button"
        role="menuitem"
        :disabled="action.disabledReason !== null"
        :title="action.disabledReason ?? ''"
        class="flex cursor-pointer items-center gap-2 rounded-control border-0 bg-transparent px-2 py-1.5 text-left text-[13px] whitespace-nowrap text-text enabled:hover:bg-surface-hover focus-visible:bg-surface-hover focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
        data-testid="sprint-menu-item"
        :data-action="action.key"
        @click="choose(action)"
      >
        <AppIcon :name="action.key.startsWith('add') ? 'plus' : 'close'" />
        {{ action.label }}
      </button>
    </div>
  </Teleport>
  <AppDialog
    :open="confirming !== null"
    :title="confirming?.action.title ?? ''"
    :dismissible="!pending"
    @close="cancel"
  >
    <ul class="m-0 pl-5 text-[13px] text-text-secondary">
      <li v-for="(consequence, index) in confirming?.action.consequences ?? []" :key="index">
        {{ consequence }}
      </li>
    </ul>
    <ErrorBanner v-if="error" :error="error" title="The change was refused." />
    <template #actions>
      <AppButton data-testid="sprint-confirm-cancel" :disabled="pending" @click="cancel"
        >Cancel</AppButton
      >
      <AppButton
        variant="primary"
        data-testid="sprint-confirm"
        :disabled="pending"
        @click="confirm"
      >
        {{ confirming?.action.confirmLabel }}
      </AppButton>
    </template>
  </AppDialog>
</template>
