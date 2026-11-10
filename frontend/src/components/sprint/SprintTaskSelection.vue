<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { BacklogMoveTarget } from '../../api/backlog'
import { selectUpTo, type SelectableTask } from './selectionBound'

/**
 * Task selection step of the sprint start: the whole team backlog (Done tasks excluded), a click
 * on a task bounds the selection (selectUpTo); a task not Ready for work cannot be the bound: an
 * error is shown and nothing is selected (TASK 121, the server answers 422). The backlog can be reordered first: move is
 * emitted for the parent to call the API and pass the new items, which resets the selection.
 */
const props = defineProps<{
  items: (SelectableTask & { title: string })[]
}>()

const emit = defineEmits<{
  move: [taskId: number, target: BacklogMoveTarget]
  continue: [taskIds: number[]]
}>()

const bound = ref<number | null>(null)
/** Title of the clicked task when it is not Ready for work (refused as a bound, like the server). */
const refusedTitle = ref<string | null>(null)

const listed = computed(() => props.items.filter((item) => item.status !== 'done'))
const selected = computed(() => (bound.value === null ? [] : selectUpTo(listed.value, bound.value)))

watch(
  () => props.items,
  () => {
    bound.value = null
    refusedTitle.value = null
  },
)

function clickTask(item: SelectableTask & { title: string }) {
  if (!item.readyForWork) {
    bound.value = null
    refusedTitle.value = item.title
    return
  }
  refusedTitle.value = null
  bound.value = item.id
}

function moveUp(index: number) {
  emit('move', listed.value[index].id, { beforeTaskId: listed.value[index - 1].id })
}

function moveDown(index: number) {
  emit('move', listed.value[index].id, { afterTaskId: listed.value[index + 1].id })
}
</script>

<template>
  <div>
    <ol>
      <li
        v-for="(item, index) in listed"
        :key="item.id"
        :data-testid="`sprint-task-${item.id}`"
        :data-selected="String(selected.includes(item.id))"
        @click="clickTask(item)"
      >
        <span>{{ item.title }}</span>
        <span v-if="item.readyForWork">Ready for work</span>
        <button
          type="button"
          :data-testid="`move-up-${item.id}`"
          :disabled="index === 0"
          @click.stop="moveUp(index)"
        >
          ↑
        </button>
        <button
          type="button"
          :data-testid="`move-down-${item.id}`"
          :disabled="index === listed.length - 1"
          @click.stop="moveDown(index)"
        >
          ↓
        </button>
      </li>
    </ol>
    <p v-if="refusedTitle !== null" role="alert" data-testid="sprint-selection-bound-error">
      {{ refusedTitle }} n'est pas Ready for work : elle ne peut pas borner la sélection du sprint.
    </p>
    <p v-if="bound !== null && selected.length === 0" data-testid="sprint-selection-empty">
      Sélectionnez au moins une tâche Ready for work : la première tâche du backlog n'est pas prête.
    </p>
    <button
      type="button"
      data-testid="sprint-selection-continue"
      :disabled="selected.length === 0"
      @click="emit('continue', selected)"
    >
      Continuer ({{ selected.length }})
    </button>
  </div>
</template>
