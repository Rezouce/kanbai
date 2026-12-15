<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from '../ui/AppButton.vue';
import {
  hasFilters,
  type BacklogFilters,
  type FilterChoice,
  type FilterGroup,
  type FilterKey,
  type SprintTasks,
} from './backlog.js';

/**
 * Filters bar of the backlog (v1 `TaskFilterBar`): one drop-down of checkboxes per filter, whose
 * button names the single selected value or counts them. The filters live in the parent
 * (`v-model`). One drop-down is open at a time; a click outside or Escape closes it.
 * With `sprintName` (the active sprint), a last drop-down hides or shows the tasks of that sprint
 * (`v-model:sprint-tasks`); it is not one of the filters, so Clear filters leaves it.
 */
const props = defineProps<{ groups: readonly FilterGroup[]; sprintName?: string | null }>();
const model = defineModel<BacklogFilters>({ required: true });
const sprintTasks = defineModel<SprintTasks>('sprintTasks', { default: 'hidden' });

const SPRINT_TASKS_CHOICES: readonly { value: SprintTasks; label: string }[] = [
  { value: 'hidden', label: 'Hidden' },
  { value: 'shown', label: 'Shown' },
];

/** The choices, plus selected values the choices do not hold (from a URL). */
function choicesOf(group: FilterGroup): FilterChoice[] {
  const known = new Set(group.choices.map((choice) => choice.value));
  const extra = (model.value[group.key] as readonly string[])
    .filter((value) => !known.has(value))
    .map((value) => ({ value, label: value === '' ? '(none)' : value }));
  return [...group.choices, ...extra];
}

const groupsWithChoices = computed(() =>
  props.groups.map((group) => ({ ...group, all: choicesOf(group) })),
);

function selected(key: FilterKey): readonly string[] {
  return model.value[key];
}

function summary(group: FilterGroup & { all: FilterChoice[] }): string {
  const values = selected(group.key);
  if (values.length !== 1) return '';
  return group.all.find((choice) => choice.value === values[0])?.label ?? '';
}

function toggle(key: FilterKey, value: string, on: boolean): void {
  const current = selected(key);
  const next = on ? [...current, value] : current.filter((item) => item !== value);
  model.value = { ...model.value, [key]: [...new Set(next)] };
}

function clear(): void {
  const next = { ...model.value };
  for (const group of props.groups) (next[group.key] as string[]) = [];
  model.value = next;
}

const bar = ref<HTMLElement | null>(null);
const dropdowns = () => [...(bar.value?.querySelectorAll('details') ?? [])];

function onToggle(event: Event): void {
  const opened = event.target as HTMLDetailsElement;
  if (!opened.open) return;
  for (const details of dropdowns()) if (details !== opened) details.open = false;
}

function onPointerDown(event: PointerEvent): void {
  for (const details of dropdowns()) {
    if (details.open && !details.contains(event.target as Node)) details.open = false;
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Escape') return;
  const opened = dropdowns().find((details) => details.open);
  if (opened === undefined) return;
  opened.open = false;
  opened.querySelector('summary')?.focus();
}

onMounted(() => document.addEventListener('pointerdown', onPointerDown));
onBeforeUnmount(() => document.removeEventListener('pointerdown', onPointerDown));
</script>

<template>
  <div
    ref="bar"
    class="flex flex-wrap items-center gap-1.5"
    role="group"
    aria-label="Filters"
    data-testid="backlog-filters"
    @keydown="onKeydown"
  >
    <span class="mr-1 text-xs font-semibold text-text-muted">Filters</span>
    <details
      v-for="group in groupsWithChoices"
      :key="group.key"
      class="relative"
      :data-testid="`filter-${group.key}`"
      @toggle="onToggle"
    >
      <summary
        class="inline-flex min-h-7 cursor-pointer list-none items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium select-none [&::-webkit-details-marker]:hidden"
        :class="
          selected(group.key).length > 0
            ? 'border-accent bg-accent-soft text-accent-text'
            : 'border-border-strong bg-surface text-text-secondary hover:bg-surface-hover'
        "
        :data-testid="`filter-toggle-${group.key}`"
      >
        <span>
          {{ group.title }}<template v-if="summary(group)">: {{ summary(group) }}</template>
        </span>
        <span
          v-if="selected(group.key).length > 1"
          class="rounded-full bg-accent px-1.5 text-[10px] leading-4 text-on-accent"
          :data-testid="`filter-count-${group.key}`"
          >{{ selected(group.key).length }}<span class="sr-only"> selected</span></span
        >
      </summary>
      <fieldset
        class="absolute top-full left-0 z-30 mt-1 flex max-h-72 min-w-48 flex-col gap-0.5 overflow-y-auto rounded-card border border-border bg-surface p-1.5 shadow-popover"
      >
        <legend class="sr-only">{{ group.title }}</legend>
        <p v-if="group.all.length === 0" class="m-0 px-2 py-1 text-xs text-text-muted">No choice</p>
        <label
          v-for="choice in group.all"
          :key="choice.value"
          class="flex cursor-pointer items-center gap-2 rounded-control px-2 py-1 text-[13px] whitespace-nowrap text-text hover:bg-surface-hover"
        >
          <input
            type="checkbox"
            class="size-3.5 accent-accent"
            :checked="selected(group.key).includes(choice.value)"
            :data-testid="`filter-option-${group.key}`"
            :data-value="choice.value"
            @change="toggle(group.key, choice.value, ($event.target as HTMLInputElement).checked)"
          />
          {{ choice.label }}
        </label>
      </fieldset>
    </details>
    <details v-if="sprintName" class="relative" data-testid="filter-sprintTasks" @toggle="onToggle">
      <summary
        class="inline-flex min-h-7 cursor-pointer list-none items-center gap-1.5 rounded-full border px-2.5 text-xs font-medium select-none [&::-webkit-details-marker]:hidden"
        :class="
          sprintTasks === 'hidden'
            ? 'border-accent bg-accent-soft text-accent-text'
            : 'border-border-strong bg-surface text-text-secondary hover:bg-surface-hover'
        "
        data-testid="filter-toggle-sprintTasks"
      >
        {{ sprintName }} tasks: {{ sprintTasks === 'hidden' ? 'hidden' : 'shown' }}
      </summary>
      <fieldset
        class="absolute top-full left-0 z-30 mt-1 flex min-w-48 flex-col gap-0.5 rounded-card border border-border bg-surface p-1.5 shadow-popover"
      >
        <legend class="sr-only">Tasks of {{ sprintName }}</legend>
        <label
          v-for="choice in SPRINT_TASKS_CHOICES"
          :key="choice.value"
          class="flex cursor-pointer items-center gap-2 rounded-control px-2 py-1 text-[13px] whitespace-nowrap text-text hover:bg-surface-hover"
        >
          <input
            v-model="sprintTasks"
            type="radio"
            name="sprint-tasks"
            class="size-3.5 accent-accent"
            :value="choice.value"
            data-testid="filter-option-sprintTasks"
            :data-value="choice.value"
          />
          {{ choice.label }}
        </label>
      </fieldset>
    </details>
    <AppButton
      v-if="hasFilters(model)"
      variant="ghost"
      size="sm"
      icon="close"
      data-testid="filters-clear"
      @click="clear"
    >
      Clear filters
    </AppButton>
  </div>
</template>
