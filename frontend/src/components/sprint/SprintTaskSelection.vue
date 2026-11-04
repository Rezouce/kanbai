<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { BacklogMoveTarget } from '../../api/backlog'
import { selectUpTo, type SelectableTask } from './selectionBound'

/**
 * Task selection step of the sprint start: the whole team backlog (Done tasks excluded), a click
 * on a task bounds the selection (selectUpTo). The backlog can be reordered first: move is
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

const listed = computed(() => props.items.filter((item) => item.status !== 'done'))
const selected = computed(() => (bound.value === null ? [] : selectUpTo(listed.value, bound.value)))

watch(
  () => props.items,
  () => {
    bound.value = null
  },
)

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
        @click="bound = item.id"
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
    <p v-if="bound !== null && selected.length === 0" data-testid="sprint-selection-empty">
      Select at least one Ready for work task: the first task of the backlog is not ready.
    </p>
    <button
      type="button"
      data-testid="sprint-selection-continue"
      :disabled="selected.length === 0"
      @click="emit('continue', selected)"
    >
      Continue ({{ selected.length }})
    </button>
  </div>
</template>
