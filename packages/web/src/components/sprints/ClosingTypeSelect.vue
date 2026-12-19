<script setup lang="ts">
import { computed, watch } from 'vue';
import { useApi } from '../../composables/useApi.js';
import { useOptimisticField, type WriteQueue } from '../../composables/useOptimisticField.js';
import AppIcon from '../ui/AppIcon.vue';
import { PILL_CHEVRON, PILL_SELECT, PILL_TONES } from '../ui/pill.js';
import SaveStatus from '../ui/SaveStatus.vue';
import { taskEndpoint } from '../task/task.js';
import type { ClosingTask } from './closing.js';

/**
 * Type of a task in the closing form, written on the forge at once, as in the backlog. The
 * closing writes the types read from the forge in the milestone descriptions. `changed` gives
 * the type read back after the write; `saving` says whether a write is on its way, so that the
 * sprint is not closed meanwhile.
 */
const props = defineProps<{
  task: ClosingTask;
  /** Type keys of the task's repository, empty when its rules are not known. */
  types: readonly string[];
  disabled?: boolean;
  /** Shared with the other writes of the task, so that the forge receives them in order. */
  queue?: WriteQueue;
}>();
const emit = defineEmits<{
  changed: [type: string | null];
  saving: [saving: boolean];
}>();

const { send } = useApi();

const type = useOptimisticField(
  () => props.task.type,
  async (next: string | null) => {
    const { repo, number } = props.task.ref;
    const body = await send((api) =>
      taskEndpoint(api).type.$put({
        param: { host: repo.host, path: repo.path, number: String(number) },
        json: { type: next ?? '' },
      }),
    );
    emit('changed', body.task.type);
  },
  props.queue === undefined ? {} : { queue: props.queue },
);

watch(
  () => type.state.value === 'saving',
  (saving) => emit('saving', saving),
);

/** The repository's types, plus the task's own when `.kanbai.yaml` does not list it. */
const options = computed(() => {
  const current = type.value.value;
  return current === null || props.types.includes(current)
    ? props.types
    : [...props.types, current];
});

function onChange(event: Event): void {
  void type.set((event.target as HTMLSelectElement).value);
}
</script>

<template>
  <span class="flex flex-col items-start gap-1">
    <span class="flex items-center gap-1">
      <span class="group relative inline-flex items-center">
        <select
          :value="type.value.value ?? ''"
          :aria-label="`Type of ${task.title}`"
          :disabled="disabled || types.length === 0"
          :title="types.length === 0 ? 'The rules of this repository cannot be read.' : ''"
          :class="[PILL_SELECT, PILL_TONES[type.value.value === null ? 'neutral' : 'violet']]"
          data-testid="closing-type-select"
          :data-type="type.value.value ?? ''"
          @change="onChange"
        >
          <option v-if="type.value.value === null" value="" disabled>No type</option>
          <option v-for="key in options" :key="key" :value="key">
            {{ key }}{{ types.includes(key) ? '' : ' (unknown)' }}
          </option>
        </select>
        <AppIcon name="chevron" :size="10" :class="PILL_CHEVRON" />
      </span>
      <SaveStatus :state="type.state.value" class="w-3" />
    </span>
    <span
      v-if="type.error.value"
      role="alert"
      class="max-w-48 text-xs text-danger-text"
      data-testid="closing-type-error"
      >{{ type.error.value.message }}</span
    >
  </span>
</template>
