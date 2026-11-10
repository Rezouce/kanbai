<script setup lang="ts">
import { ref } from 'vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'
import { updateTask, type RichTextDocument, type Task } from '@/api/tasks'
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
}>()

const title = ref(props.task.title)
const storyPoints = ref<number | string | null>(props.task.storyPoints ?? null)
const description = ref<RichTextDocument | null>(props.task.description)
const dod = ref<RichTextDocument | null>(props.task.dod)
const error = ref<string | null>(null)
const saving = ref(false)

async function save(): Promise<void> {
  error.value = null
  saving.value = true
  try {
    const points = storyPoints.value
    const saved = await updateTask(props.task.id, {
      title: title.value,
      description: description.value,
      dod: dod.value,
      storyPoints: points === null || points === '' ? null : Number(points),
    })
    emit('saved', saved)
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Task update failed.'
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
    <button type="button" data-testid="task-edit-save" :disabled="saving" @click="save">Save</button>
    <button type="button" data-testid="task-edit-cancel" @click="emit('cancel')">Cancel</button>
  </form>
</template>
