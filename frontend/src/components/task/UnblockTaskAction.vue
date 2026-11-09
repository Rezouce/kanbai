<script setup lang="ts">
import { computed, ref } from 'vue'
import { TaskBlockingError, unblockTask, type UnblockAssignment } from '../../api/tasks'

/**
 * Unblocking of a task (POST /api/tasks/{id}/unblock). An assigned developer unblocks simply;
 * otherwise a prompt offers to assign oneself, to replace the first assignee, or to cancel.
 */
const props = defineProps<{
  taskId: number
  assignees: { id: number; name: string }[]
  currentDeveloperId?: number | null
}>()
const emit = defineEmits<{ unblocked: [] }>()

const open = ref(false)
const pending = ref(false)
const error = ref<string | null>(null)
const choiceRequired = ref(false)

const assigned = computed(() => props.currentDeveloperId != null && props.assignees.some((a) => a.id === props.currentDeveloperId))
const simple = computed(() => assigned.value && !choiceRequired.value)
const first = computed(() => props.assignees[0] ?? null)

function show(): void {
  error.value = null
  choiceRequired.value = false
  open.value = true
}

async function submit(assignment?: UnblockAssignment): Promise<void> {
  if (pending.value) {
    return
  }
  pending.value = true
  error.value = null
  try {
    await unblockTask(props.taskId, assignment)
    open.value = false
    emit('unblocked')
  } catch (e) {
    if (e instanceof TaskBlockingError && e.code === 'assignment_choice_required') {
      choiceRequired.value = true
    } else {
      error.value = e instanceof Error ? e.message : 'Le déblocage a échoué.'
    }
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <span>
    <button type="button" data-testid="action-unblock" @click="show">Débloquer</button>
    <div v-if="open" role="dialog" aria-modal="true" aria-label="Débloquer cette tâche ?" data-testid="unblock-dialog">
      <h2>Débloquer cette tâche ?</h2>
      <p v-if="error" role="alert">{{ error }}</p>
      <template v-if="simple">
        <button type="button" data-testid="unblock-confirm" :disabled="pending" @click="submit()">Débloquer</button>
      </template>
      <template v-else>
        <p v-if="assignees.length > 1 && first" data-testid="unblock-replace-note">
          Le remplacement ne concerne que le premier assigné ({{ first.name }}) ; les autres assignés sont conservés.
        </p>
        <button type="button" data-testid="unblock-choice-self" :disabled="pending" @click="submit('self')">M'assigner</button>
        <button v-if="assignees.length > 0" type="button" data-testid="unblock-choice-replace_first" :disabled="pending" @click="submit('replace_first')">
          Remplacer le premier assigné
        </button>
      </template>
      <button type="button" data-testid="unblock-cancel" :disabled="pending" @click="open = false">Annuler</button>
    </div>
  </span>
</template>
