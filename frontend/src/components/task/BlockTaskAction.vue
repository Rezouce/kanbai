<script setup lang="ts">
import { computed, ref } from 'vue'
import { blockTask } from '../../api/tasks'
import { apiErrorLabel } from '../display/frenchDisplay'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'

/** Blocking of a task: a confirmation prompt with a mandatory comment (POST /api/tasks/{id}/block). */
const props = defineProps<{ taskId: number; taskTitle: string; triggerTestId?: string }>()
const emit = defineEmits<{ blocked: [] }>()

const comment = ref('')
const disabled = computed(() => comment.value.trim() === '')

const confirmation = ref<InstanceType<typeof ConfirmedAction> | null>(null)

// Opens the confirmation prompt from another control (e.g. the Kanban card menu).
defineExpose({ open: () => confirmation.value?.show() })

async function block(): Promise<void> {
  try {
    await blockTask(props.taskId, comment.value.trim())
  } catch (e) {
    throw new Error(apiErrorLabel(e, 'Le blocage a échoué.', props.taskTitle))
  }
  emit('blocked')
}
</script>

<template>
  <ConfirmedAction
    ref="confirmation"
    trigger-label="Bloquer"
    title="Bloquer cette tâche ?"
    :consequences="consequencesOf('block', { taskTitle })"
    confirm-label="Bloquer"
    :trigger-test-id="triggerTestId"
    :confirm-disabled="disabled"
    :action="block"
    @opened="comment = ''"
  >
    <label>
      Commentaire (obligatoire)
      <textarea v-model="comment" data-testid="task-block-comment" required></textarea>
    </label>
  </ConfirmedAction>
</template>
