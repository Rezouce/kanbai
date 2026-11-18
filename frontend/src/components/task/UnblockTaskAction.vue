<script setup lang="ts">
import { computed, ref } from 'vue'
import { apiErrorLabel } from '../display/frenchDisplay'
import { consequencesOf } from '../confirm/sensitiveOperations'
import { TaskBlockingError, unblockTask, type UnblockAssignment } from '../../api/tasks'

/**
 * Unblocking of a task (POST /api/tasks/{id}/unblock). An assigned developer unblocks simply;
 * otherwise a prompt offers to assign oneself, to replace the first assignee, or to cancel.
 */
const props = defineProps<{
  taskId: number
  taskTitle: string
  assignees: { id: number; name: string }[]
  currentDeveloperId?: number | null
  /** Hides the trigger button (dialog opened from elsewhere, e.g. a Kanban card menu, via `open()`). */
  hideTrigger?: boolean
}>()
const emit = defineEmits<{ unblocked: [] }>()

const open = ref(false)
const pending = ref(false)
const error = ref<string | null>(null)
const choiceRequired = ref(false)
const offered = ref<string[] | null>(null)

const assigned = computed(() => props.currentDeveloperId != null && props.assignees.some((a) => a.id === props.currentDeveloperId))
const simple = computed(() => assigned.value && !choiceRequired.value)
const canSelf = computed(() => offered.value === null || offered.value.includes('self'))
const canReplace = computed(() => (offered.value === null ? props.assignees.length > 0 : offered.value.includes('replace_first')))
const consequences = computed(() => consequencesOf('unblock', { taskTitle: props.taskTitle }))
const first = computed(() => props.assignees[0] ?? null)
// The line specific to a choice: consequencesOf() with the choice, minus the common line.
function choiceLine(choice: 'self' | 'replace_first'): string {
  const all = consequencesOf('unblock', { taskTitle: props.taskTitle, choice, replacedAssigneeName: first.value?.name })
  return all.filter((line) => !consequences.value.includes(line)).join(' ')
}

function show(): void {
  error.value = null
  choiceRequired.value = false
  offered.value = null
  open.value = true
}

defineExpose({ open: show })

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
      offered.value = e.options.length > 0 ? e.options : null
    } else {
      error.value = apiErrorLabel(e, 'Le déblocage a échoué.', props.taskTitle)
    }
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <span class="unblock-action">
    <button v-if="!hideTrigger" type="button" data-testid="action-unblock" @click="show">Débloquer</button>
    <div v-if="open" role="dialog" aria-modal="true" aria-label="Débloquer cette tâche ?" data-testid="unblock-dialog">
      <h2>Débloquer cette tâche ?</h2>
      <p v-if="error" role="alert">{{ error }}</p>
      <ul v-if="consequences.length > 0" data-testid="unblock-consequences">
        <li v-for="line in consequences" :key="line">{{ line }}</li>
      </ul>
      <template v-if="simple">
        <button type="button" class="btn-primary" data-testid="unblock-confirm" :disabled="pending" @click="submit()">Débloquer</button>
      </template>
      <template v-else>
        <p v-if="canReplace && assignees.length > 1 && first" data-testid="unblock-replace-note">
          Le remplacement ne concerne que le premier assigné ({{ first.name }}) ; les autres assignés sont conservés.
        </p>
        <div v-if="canSelf">
          <p data-testid="unblock-consequence-self">{{ choiceLine('self') }}</p>
          <button type="button" data-testid="unblock-choice-self" :disabled="pending" @click="submit('self')">M'assigner</button>
        </div>
        <div v-if="canReplace">
          <p data-testid="unblock-consequence-replace_first">{{ choiceLine('replace_first') }}</p>
          <button type="button" data-testid="unblock-choice-replace_first" :disabled="pending" @click="submit('replace_first')">
            Remplacer le premier assigné
          </button>
        </div>
      </template>
      <button type="button" data-testid="unblock-cancel" :disabled="pending" @click="open = false">Annuler</button>
    </div>
  </span>
</template>
