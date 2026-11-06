<script setup lang="ts">
import { onMounted, ref } from 'vue'
import ConfirmedAction from '../components/confirm/ConfirmedAction.vue'
import {
  archiveProject,
  createProject,
  deleteProject,
  listProjects,
  reactivateProject,
  updateProject,
  type Project,
} from '../api/projects'

const projects = ref<Project[]>([])
const error = ref<string | null>(null)
const createName = ref('')
const createUrl = ref('')
const editingId = ref<number | null>(null)
const editName = ref('')
const editUrl = ref('')

function sortByName(list: Project[]): Project[] {
  return [...list].sort((a, b) => a.name.localeCompare(b.name))
}

function replace(project: Project): void {
  projects.value = sortByName(projects.value.map((p) => (p.id === project.id ? project : p)))
}

async function attempt(action: () => Promise<void>): Promise<void> {
  error.value = null
  try {
    await action()
  } catch (e) {
    error.value = e instanceof Error ? e.message : String(e)
  }
}

onMounted(() =>
  attempt(async () => {
    projects.value = await listProjects(true)
  }),
)

const create = (): Promise<void> =>
  attempt(async () => {
    const project = await createProject({ name: createName.value, url: createUrl.value.trim() || null })
    projects.value = sortByName([...projects.value, project])
    createName.value = ''
    createUrl.value = ''
  })

function startEdit(project: Project): void {
  editingId.value = project.id
  editName.value = project.name
  editUrl.value = project.url ?? ''
}

const saveEdit = (): Promise<void> =>
  attempt(async () => {
    if (editingId.value === null) {
      return
    }
    replace(await updateProject(editingId.value, { name: editName.value, url: editUrl.value.trim() || null }))
    editingId.value = null
  })

const reactivate = (project: Project): Promise<void> =>
  attempt(async () => replace(await reactivateProject(project.id)))

// Confirmed actions: errors are shown by the confirmation dialog itself.
const confirmArchive = async (project: Project): Promise<void> => {
  replace(await archiveProject(project.id))
}

const confirmRemove = async (project: Project): Promise<void> => {
  await deleteProject(project.id)
  projects.value = projects.value.filter((p) => p.id !== project.id)
}
</script>

<template>
  <section data-testid="view-projects">
    <h1>Projets</h1>
    <p v-if="error" role="alert">{{ error }}</p>

    <form data-testid="project-create-form" @submit.prevent="create">
      <label>Nom <input v-model="createName" type="text" data-testid="project-create-name" /></label>
      <label>URL <input v-model="createUrl" type="text" data-testid="project-create-url" /></label>
      <button type="submit">Créer le projet</button>
    </form>

    <ul>
      <li v-for="project in projects" :key="project.id" data-testid="project-row" :data-archived="String(project.archived)">
        <span data-testid="project-name">{{ project.name }}</span>
        <form v-if="editingId === project.id" data-testid="project-edit-form" @submit.prevent="saveEdit">
          <label>Nom <input v-model="editName" type="text" data-testid="project-edit-name" /></label>
          <label>URL <input v-model="editUrl" type="text" data-testid="project-edit-url" /></label>
          <button type="submit">Enregistrer</button>
          <button type="button" @click="editingId = null">Annuler</button>
        </form>
        <template v-else>
          <span v-if="project.archived"> (archivé)</span>
          <a v-if="project.url" :href="project.url" data-testid="project-url" target="_blank" rel="noopener noreferrer">{{ project.url }}</a>
          <button type="button" data-testid="project-edit" @click="startEdit(project)">Modifier</button>
          <ConfirmedAction
            v-if="!project.archived"
            trigger-test-id="project-archive"
            trigger-label="Archiver"
            :title="`Archiver le projet « ${project.name} » ?`"
            :consequences="['Le projet ne sera plus proposé dans les suggestions de projet.', 'Il pourra être réactivé à tout moment.']"
            confirm-label="Archiver"
            :action="() => confirmArchive(project)"
          />
          <button v-else type="button" data-testid="project-reactivate" @click="reactivate(project)">Réactiver</button>
          <ConfirmedAction
            trigger-test-id="project-delete"
            trigger-label="Supprimer"
            :title="`Supprimer le projet « ${project.name} » ?`"
            :consequences="['La suppression est définitive.', 'Un projet qui contient des tâches ne peut pas être supprimé.']"
            confirm-label="Supprimer"
            :action="() => confirmRemove(project)"
          />
        </template>
      </li>
    </ul>
  </section>
</template>
