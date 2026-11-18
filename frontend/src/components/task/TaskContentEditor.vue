<script setup lang="ts">
import { onMounted, ref } from 'vue'
import RichTextEditor from '../richtext/RichTextEditor.vue'
import { TaskUpdateError, updateTask, type RichTextDocument, type Task, type TaskPatch } from '@/api/tasks'
import { discardTaskAttachments, type AnonymizationConfirm, type Attachment } from '@/api/attachments'
import { fetchTeamTaskTypes } from '@/api/taskTypes'
import type { Project } from '@/api/projects'
import ProjectAutocomplete from '../project/ProjectAutocomplete.vue'

/**
 * Edits the title, the story points, the description and the DoD of an existing task with the same rich editor (uploads go
 * to the `description` / `dod` attachment context), plus its project (an existing active project picked among the
 * suggestions: the PATCH takes a `projectId`, never a project name) and its type (among the types of the task's team,
 * loaded on mount; the current type is always offered). Saves with PATCH /api/tasks/{id}, sending only the changed fields.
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
  projectId: props.task.project.id,
  typeId: props.task.type.id,
}

const title = ref(props.task.title)
const storyPoints = ref<number | string | null>(props.task.storyPoints ?? null)
const description = ref<RichTextDocument | null>(props.task.description)
const dod = ref<RichTextDocument | null>(props.task.dod)
const projectName = ref(props.task.project.name)
// The project the text stands for: the current one, or the last one picked among the suggestions.
const pickedProject = ref({ id: props.task.project.id, name: props.task.project.name })
const typeId = ref(props.task.type.id)
const typeOptions = ref<{ id: number; name: string }[]>([{ id: props.task.type.id, name: props.task.type.name }])
const error = ref<string | null>(null)
const saving = ref(false)
const conflict = ref(false)

// TASK 197: ids of the files uploaded by the editors during this session (upload order). A file stays
// in the task only if the saved content references it: the others are discarded on cancel / after saving.
const uploadedIds: number[] = []

function onAttachmentAdded(attachment: Attachment): void {
  uploadedIds.push(attachment.id)
}

/** Every attachmentId referenced by a TipTap document. */
function referencedIds(node: unknown, found = new Set<number>()): Set<number> {
  if (Array.isArray(node)) {
    node.forEach((child) => referencedIds(child, found))
  } else if (node !== null && typeof node === 'object') {
    const record = node as Record<string, unknown>
    const id = (record.attrs as { attachmentId?: unknown } | undefined)?.attachmentId
    if (typeof id === 'number') {
      found.add(id)
    }
    referencedIds(record.content, found)
  }
  return found
}

/** One request, failure ignored (the backend ignores what is still referenced). */
async function discardUploads(ids: number[]): Promise<void> {
  if (ids.length === 0) {
    return
  }
  try {
    await discardTaskAttachments(props.task.id, ids)
  } catch {
    // Best effort: an orphan file is only a leftover attachment.
  }
}

async function cancel(): Promise<void> {
  const ids = uploadedIds.splice(0)
  emit('cancel')
  await discardUploads(ids)
}

function onProjectSelect(project: Project): void {
  pickedProject.value = { id: project.id, name: project.name }
}

onMounted(async () => {
  try {
    const entries = await fetchTeamTaskTypes(props.task.team.id)
    if (!Array.isArray(entries)) {
      return
    }
    const options = entries
      .filter((entry) => entry?.taskType && typeof entry.taskType.id === 'number')
      .map((entry) => ({ id: entry.taskType.id, name: entry.taskType.name }))
    if (!options.some((option) => option.id === initial.typeId)) {
      options.unshift({ id: initial.typeId, name: props.task.type.name })
    }
    typeOptions.value = options
  } catch {
    // Keep the current type as the only option.
  }
})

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
  if (pickedProject.value.id !== initial.projectId) {
    patch.projectId = pickedProject.value.id
  }
  if (Number(typeId.value) !== initial.typeId) {
    patch.typeId = Number(typeId.value)
  }
  return patch
}

async function save(): Promise<void> {
  error.value = null
  if (projectName.value.trim() !== pickedProject.value.name) {
    conflict.value = false
    error.value = "Choisissez un projet existant dans la liste : le projet d'une tâche existante ne peut pas être créé ici."
    return
  }
  conflict.value = false
  saving.value = true
  try {
    const saved = await updateTask(props.task.id, buildPatch())
    emit('saved', saved)
    // Files uploaded then removed from the content, whatever the PATCH carried, are discarded too.
    const kept = referencedIds([saved.description, saved.dod])
    await discardUploads(uploadedIds.splice(0).filter((id) => !kept.has(id)))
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
      <input v-model.number="storyPoints" type="number" min="0" step="any" data-testid="task-edit-story-points" />
    </label>
    <div data-testid="task-edit-project">
      <span>Projet</span>
      <ProjectAutocomplete v-model="projectName" :allow-create="false" @select="onProjectSelect" />
    </div>
    <label>
      Type
      <select v-model="typeId" data-testid="task-edit-type">
        <option v-for="option in typeOptions" :key="option.id" :value="option.id">{{ option.name }}</option>
      </select>
    </label>
    <section data-testid="task-edit-description">
      <h3>Description</h3>
      <RichTextEditor v-model="description" :task-id="task.id" attachment-context="description" :confirm-anonymization="confirmAnonymization" @attachment-added="onAttachmentAdded" />
    </section>
    <section data-testid="task-edit-dod">
      <h3>Définition de terminé (DoD)</h3>
      <RichTextEditor v-model="dod" :task-id="task.id" attachment-context="dod" :confirm-anonymization="confirmAnonymization" @attachment-added="onAttachmentAdded" />
    </section>
    <p v-if="error" role="alert" data-testid="task-edit-error">{{ error }}</p>
    <button v-if="conflict" type="button" data-testid="task-edit-reload" @click="emit('reload')">Recharger</button>
    <button type="button" data-testid="task-edit-save" :disabled="saving" @click="save">Enregistrer</button>
    <button type="button" data-testid="task-edit-cancel" @click="cancel">Annuler</button>
  </form>
</template>
