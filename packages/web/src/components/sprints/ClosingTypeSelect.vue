<script setup lang="ts">
import { computed, watch } from 'vue';
import { useApi } from '../../composables/useApi.js';
import { useOptimisticField, type WriteQueue } from '../../composables/useOptimisticField.js';
import AppIcon from '../ui/AppIcon.vue';
import { PILL_CHEVRON, PILL_SELECT, PILL_TONES } from '../ui/pill.js';
import SaveStatus from '../ui/SaveStatus.vue';
import { taskEndpoint, taskParam, typeChoices } from '../task/task.js';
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
    const body = await send((api) =>
      taskEndpoint(api).type.$put({ param: taskParam(props.task.ref), json: { type: next ?? '' } }),
    );
    emit('changed', body.task.type);
  },
  props.queue === undefined ? {} : { queue: props.queue },
);

watch(
  () => type.state.value === 'saving',
  (saving) => emit('saving', saving),
);

const options = computed(() => typeChoices(props.types, type.value.value));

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
          :title="
            types.length === 0
              ? 'The rules of this repository cannot be read.'
              : (type.value.value ?? '')
          "
          :class="[
            PILL_SELECT,
            PILL_TONES[type.value.value === null ? 'neutral' : 'violet'],
            // A long type is cut, so that the Task column keeps the table in its frame.
            'max-w-28 truncate',
          ]"
          data-testid="closing-type-select"
          :data-type="type.value.value ?? ''"
          @change="onChange"
        >
          <option v-if="type.value.value === null" value="" disabled>No type</option>
          <option v-for="choice in options" :key="choice.value" :value="choice.value">
            {{ choice.label }}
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
