<script setup lang="ts">
import { ref } from 'vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'
import { TaskUpdateError, updateTask, type RichTextDocument, type Task, type TaskPatch } from '@/api/tasks'
import type { AnonymizationConfirm } from '@/api/attachments'

/**
 * Edits the title, the story points, the description and the DoD of an existing task with the same rich editor (uploads go
 * to the `description` / `dod` attachment context). Saves with PATCH /api/tasks/{id}.
 */
const props = defineProps<{
  task: Task
  confirmAnonymization?: AnonymizationConfirm
}>()

const emit = defineEmits<{
  saved: [task: Task]
  cancel: []
  reload: []
}>()

// What the form was initialised from: the baseline of the diff and the version to send (the task prop may be
// mutated in place afterwards).
const initial = {
  version: props.task.version,
  title: props.task.title,
  storyPoints: props.task.storyPoints ?? null,
  description: JSON.stringify(props.task.description ?? null),
  dod: JSON.stringify(props.task.dod ?? null),
}

const title = ref(props.task.title)
const storyPoints = ref<number | string | null>(props.task.storyPoints ?? null)
const description = ref<RichTextDocument | null>(props.task.description)
const dod = ref<RichTextDocument | null>(props.task.dod)
const error = ref<string | null>(null)
const saving = ref(false)
const conflict = ref(false)

// Only the changed fields travel, with the version read: a concurrent edit is refused (409) instead of overwritten.
function buildPatch(): TaskPatch {
  const patch: TaskPatch = { version: initial.version }
  if (title.value !== initial.title) {
    patch.title = title.value
  }
  const points = storyPoints.value === null || storyPoints.value === '' ? null : Number(storyPoints.value)
  if (points !== initial.storyPoints) {
    patch.storyPoints = points
  }
  if (JSON.stringify(description.value ?? null) !== initial.description) {
    patch.description = description.value
  }
  if (JSON.stringify(dod.value ?? null) !== initial.dod) {
    patch.dod = dod.value
  }
  return patch
}

async function save(): Promise<void> {
  error.value = null
  conflict.value = false
  saving.value = true
  try {
    const saved = await updateTask(props.task.id, buildPatch())
    emit('saved', saved)
  } catch (e) {
    if (e instanceof TaskUpdateError && e.code === 'task_version_conflict') {
      conflict.value = true
      error.value = 'La tâche a été modifiée entre-temps.'
    } else {
      error.value = e instanceof Error ? e.message : 'Task update failed.'
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form @submit.prevent="save">
    <label>
      Title
      <input v-model="title" type="text" data-testid="task-edit-title" />
    </label>
    <label>
      Story points
      <input v-model.number="storyPoints" type="number" min="0" data-testid="task-edit-story-points" />
    </label>
    <section data-testid="task-edit-description">
      <h3>Description</h3>
      <RichTextEditor v-model="description" :task-id="task.id" attachment-context="description" :confirm-anonymization="confirmAnonymization" />
    </section>
    <section data-testid="task-edit-dod">
      <h3>Definition of done</h3>
      <RichTextEditor v-model="dod" :task-id="task.id" attachment-context="dod" :confirm-anonymization="confirmAnonymization" />
    </section>
    <p v-if="error" role="alert" data-testid="task-edit-error">{{ error }}</p>
    <button v-if="conflict" type="button" data-testid="task-edit-reload" @click="emit('reload')">Recharger</button>
    <button type="button" data-testid="task-edit-save" :disabled="saving" @click="save">Save</button>
    <button type="button" data-testid="task-edit-cancel" @click="emit('cancel')">Cancel</button>
  </form>
</template>
