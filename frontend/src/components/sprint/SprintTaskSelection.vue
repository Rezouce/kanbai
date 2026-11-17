<script setup lang="ts">
import { computed } from 'vue'
import { READY_FOR_WORK_LABEL } from '../display/frenchDisplay'
import type { BacklogMoveTarget } from '../../api/backlog'

/**
 * Task selection step of the sprint start: the whole team backlog (Done tasks excluded). The
 * selection rule (App\Domain\Sprint\SprintSelectionBound) is applied by the server only (TASK 175):
 * a click emits select for the parent to ask the server, which passes back the selected ids and,
 * on a refusal, an error message. The backlog can be reordered first: move is emitted for the
 * parent to call the API and pass the new items.
 * Keyboard (TASK 187): each row has a native « Sélectionner jusqu'ici » button (the row click stays
 * for the mouse), and the move buttons carry an explicit aria-label.
 */
const props = withDefaults(
  defineProps<{
    items: { id: number; title: string; readyForWork: boolean; status: string }[]
    /** Ids selected by the server. */
    selected?: number[]
    /** Refusal of the last click. */
    error?: string | null
  }>(),
  { selected: () => [], error: null },
)

const emit = defineEmits<{
  move: [taskId: number, target: BacklogMoveTarget]
  select: [taskId: number]
  continue: [taskIds: number[]]
}>()

const listed = computed(() => props.items.filter((item) => item.status !== 'done'))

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
        @click="emit('select', item.id)"
      >
        <span>{{ item.title }}</span>
        <span v-if="item.readyForWork">{{ READY_FOR_WORK_LABEL }}</span>
        <button
          type="button"
          :data-testid="`select-bound-${item.id}`"
          :aria-label="`Sélectionner jusqu'ici « ${item.title} »`"
          @click.stop="emit('select', item.id)"
        >
          Sélectionner jusqu'ici
        </button>
        <button
          type="button"
          :data-testid="`move-up-${item.id}`"
          :aria-label="`Monter « ${item.title} »`"
          :disabled="index === 0"
          @click.stop="moveUp(index)"
        >
          ↑
        </button>
        <button
          type="button"
          :data-testid="`move-down-${item.id}`"
          :aria-label="`Descendre « ${item.title} »`"
          :disabled="index === listed.length - 1"
          @click.stop="moveDown(index)"
        >
          ↓
        </button>
      </li>
    </ol>
    <p v-if="error !== null" role="alert" data-testid="sprint-selection-bound-error">{{ error }}</p>
    <button
      type="button"
      data-testid="sprint-selection-continue"
      :disabled="selected.length === 0"
      @click="emit('continue', [...selected])"
    >
      Continuer ({{ selected.length }})
    </button>
  </div>
</template>
