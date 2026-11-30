<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import UserAvatar from '../ui/UserAvatar.vue';
import type { ForgeUser } from './task.js';

/**
 * Text field for a login, with the matching users listed under it. The list opens with the focus
 * and follows the typed text (login or name). It shows the users as soon as they arrive, even when
 * they load after the focus. Arrow keys move in the list, Enter or a click picks the user, Escape
 * closes it. Enter with no user highlighted leaves the typed login to the surrounding form.
 */
defineOptions({ inheritAttrs: false });

const props = defineProps<{
  users: readonly ForgeUser[];
}>();
const emit = defineEmits<{ focus: []; pick: [login: string] }>();
const text = defineModel<string>({ required: true });

const listId = useId();
const open = ref(false);
const active = ref(-1);

const matches = computed(() => {
  const query = text.value.trim().toLowerCase();
  if (query === '') return props.users;
  return props.users.filter(
    (user) =>
      user.login.toLowerCase().includes(query) || (user.name ?? '').toLowerCase().includes(query),
  );
});
const expanded = computed(() => open.value && matches.value.length > 0);

watch(matches, () => (active.value = -1));

const optionId = (index: number): string => `${listId}-${String(index)}`;

function onFocus(): void {
  open.value = true;
  emit('focus');
}

function onInput(): void {
  open.value = true;
}

function close(): void {
  open.value = false;
  active.value = -1;
}

function pick(user: ForgeUser): void {
  close();
  emit('pick', user.login);
}

function move(step: number): void {
  if (!open.value) {
    open.value = true;
    return;
  }
  const count = matches.value.length;
  if (count === 0) return;
  active.value = (active.value + step + count) % count;
}

function onEnter(event: KeyboardEvent): void {
  const user = expanded.value ? matches.value[active.value] : undefined;
  if (user === undefined) return;
  event.preventDefault();
  pick(user);
}

function onEscape(event: KeyboardEvent): void {
  if (!expanded.value) return;
  event.preventDefault();
  close();
}
</script>

<template>
  <div class="relative flex min-w-0 flex-1">
    <input
      v-model="text"
      type="text"
      role="combobox"
      aria-autocomplete="list"
      :aria-expanded="expanded"
      :aria-controls="listId"
      :aria-activedescendant="expanded && active >= 0 ? optionId(active) : undefined"
      autocomplete="off"
      v-bind="$attrs"
      class="min-h-8 min-w-0 flex-1 rounded-control border border-border-strong bg-surface px-2.5 text-[13px] text-text"
      @focus="onFocus"
      @blur="close"
      @input="onInput"
      @keydown.down.prevent="move(1)"
      @keydown.up.prevent="move(-1)"
      @keydown.enter="onEnter"
      @keydown.esc="onEscape"
    />
    <ul
      v-show="expanded"
      :id="listId"
      role="listbox"
      aria-label="Users"
      class="absolute top-full left-0 z-30 m-0 mt-1 flex max-h-60 w-max max-w-72 min-w-full list-none flex-col gap-0.5 overflow-y-auto rounded-card border border-border bg-surface p-1 shadow-popover"
      data-testid="assign-candidates"
    >
      <li
        v-for="(user, index) in matches"
        :id="optionId(index)"
        :key="user.login"
        role="option"
        :aria-selected="index === active"
        class="flex cursor-pointer items-center gap-2 rounded-control px-2 py-1 text-[13px] text-text"
        :class="index === active ? 'bg-surface-hover' : 'hover:bg-surface-hover'"
        :data-login="user.login"
        data-testid="assign-candidate"
        @mousedown.prevent="pick(user)"
      >
        <UserAvatar :user="user" :size="20" aria-hidden="true" />
        <span class="truncate">{{ user.login }}</span>
        <span v-if="user.name" class="truncate text-text-muted">{{ user.name }}</span>
      </li>
    </ul>
  </div>
</template>
