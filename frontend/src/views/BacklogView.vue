<script setup lang="ts">
import { inject, onMounted, ref, watch, type Ref } from 'vue'
import ProjectAutocomplete from '../components/project/ProjectAutocomplete.vue'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'
import { fetchSelectedTeamId, fetchTeams, SELECTED_TEAM_ID_KEY, type TeamSummary } from '../api/account'
import { fetchBacklog } from '../api/backlog'
import { fetchTeamTaskTypes } from '../api/taskTypes'
import type { TaskType } from '../api/taskTypes'
import type { Project } from '../api/projects'
import {
  createTask,
  TaskCreationError,
  type RichTextDocument,
  type Task,
  type TaskCreationField,
} from '../api/tasks'

/**
 * Backlog: task creation form (TASK 085) and a minimal list of the team backlog (the full
 * backlog screen is TASK 092).
 */
const STATUS_LABELS: Record<Task['status'], string> = { todo: 'To do', in_progress: 'In progress', done: 'Done' }

const shellTeamId = inject<Ref<number | null> | null>(SELECTED_TEAM_ID_KEY, null)
const backlogTeamId = ref<number | null>(null)
let backlogRequest = 0
const tasks = ref<Task[]>([])
const loadError = ref('')
const includeDone = ref(false)
const includeInActiveSprint = ref(false)

const formOpen = ref(false)
const teams = ref<TeamSummary[]>([])
const types = ref<TaskType[]>([])
const title = ref('')
const projectText = ref('')
const pickedProject = ref<Project | null>(null)
const teamValue = ref('')
const typeValue = ref('')
const description = ref<RichTextDocument | null>(null)
const dod = ref<RichTextDocument | null>(null)
const storyPointsText = ref<string | number>('')
const errors = ref<Partial<Record<TaskCreationField, string>>>({})
const formError = ref('')
const submitting = ref(false)
let typesRequest = 0

async function loadBacklog(teamId: number | null): Promise<void> {
  const request = ++backlogRequest
  backlogTeamId.value = teamId
  if (teamId === null) {
    tasks.value = []
    return
  }
  try {
    const backlog = await fetchBacklog<{ items: Task[] }>(teamId, {
      includeDone: includeDone.value,
      includeInActiveSprint: includeInActiveSprint.value,
    })
    if (request !== backlogRequest) {
      return
    }
    tasks.value = backlog.items
    loadError.value = ''
  } catch (e) {
    if (request === backlogRequest) {
      loadError.value = e instanceof Error ? e.message : 'Impossible de charger le backlog.'
    }
  }
}

async function loadTypes(): Promise<void> {
  const request = ++typesRequest
  if (teamValue.value === '') {
    types.value = []
    typeValue.value = ''
    return
  }
  try {
    const offered = (await fetchTeamTaskTypes(Number(teamValue.value))).map((entry) => entry.taskType)
    if (request !== typesRequest) {
      return
    }
    types.value = offered
    if (!offered.some((type) => String(type.id) === typeValue.value)) {
      typeValue.value = ''
    }
  } catch {
    if (request === typesRequest) {
      types.value = []
      typeValue.value = ''
    }
  }
}

watch(teamValue, () => void loadTypes())

watch([includeDone, includeInActiveSprint], () => void loadBacklog(backlogTeamId.value))

watch(projectText, (text) => {
  if (pickedProject.value !== null && pickedProject.value.name !== text) {
    pickedProject.value = null
  }
})

function resetForm(): void {
  title.value = ''
  projectText.value = ''
  pickedProject.value = null
  typeValue.value = ''
  description.value = null
  dod.value = null
  storyPointsText.value = ''
  errors.value = {}
  formError.value = ''
}

async function openForm(): Promise<void> {
  resetForm()
  teamValue.value = backlogTeamId.value === null ? '' : String(backlogTeamId.value)
  formOpen.value = true
  try {
    teams.value = await fetchTeams()
  } catch {
    teams.value = []
  }
  await loadTypes()
}

function closeForm(): void {
  formOpen.value = false
}

function validate(): boolean {
  const found: Partial<Record<TaskCreationField, string>> = {}
  if (title.value.trim() === '') {
    found.title = 'Le titre est obligatoire.'
  }
  if (projectText.value.trim() === '') {
    found.project = 'Le projet est obligatoire.'
  }
  if (teamValue.value === '') {
    found.team = 'L\'équipe est obligatoire.'
  }
  if (typeValue.value === '') {
    found.type = 'Le type est obligatoire.'
  }
  const points = String(storyPointsText.value ?? '').trim()
  if (points !== '' && !(Number.isFinite(Number(points)) && Number(points) >= 0)) {
    found.storyPoints = 'Les story points doivent être un nombre positif ou nul.'
  }
  errors.value = found
  return Object.keys(found).length === 0
}

async function submit(): Promise<void> {
  formError.value = ''
  if (submitting.value || !validate()) {
    return
  }
  const points = String(storyPointsText.value ?? '').trim()
  const teamId = Number(teamValue.value)
  submitting.value = true
  try {
    await createTask({
      title: title.value.trim(),
      teamId,
      typeId: Number(typeValue.value),
      ...(pickedProject.value !== null
        ? { projectId: pickedProject.value.id }
        : { projectName: projectText.value.trim() }),
      description: description.value,
      dod: dod.value,
      storyPoints: points === '' ? null : Number(points),
    })
  } catch (e) {
    if (e instanceof TaskCreationError && Object.keys(e.fieldErrors).length > 0) {
      errors.value = e.fieldErrors
    } else {
      formError.value = e instanceof Error ? e.message : 'La création de la tâche a échoué.'
    }
    return
  } finally {
    submitting.value = false
  }
  formOpen.value = false
  // Always show the backlog of the header team, even if the task was created in another team.
  await loadBacklog(shellTeamId !== null ? shellTeamId.value : teamId)
}

if (shellTeamId !== null) {
  // The list follows the team selected in the header.
  watch(shellTeamId, (teamId) => void loadBacklog(teamId), { immediate: true })
} else {
  onMounted(async () => {
    try {
      await loadBacklog(await fetchSelectedTeamId())
    } catch {
      loadError.value = 'Impossible de charger le backlog.'
    }
  })
}
</script>

<template>
  <section data-testid="view-backlog">
    <button v-if="!formOpen" type="button" data-testid="task-create-open" @click="openForm">Nouvelle tâche</button>

    <form v-if="formOpen" data-testid="task-create-form" novalidate @submit.prevent="submit">
      <div>
        <label>
          Titre
          <input v-model="title" type="text" data-testid="task-create-title" />
        </label>
        <p v-if="errors.title" role="alert" data-testid="task-create-error-title">{{ errors.title }}</p>
      </div>

      <div data-testid="task-create-project">
        <span>Projet</span>
        <ProjectAutocomplete v-model="projectText" @select="pickedProject = $event" />
        <p v-if="errors.project" role="alert" data-testid="task-create-error-project">{{ errors.project }}</p>
      </div>

      <div>
        <label>
          Équipe
          <select v-model="teamValue" data-testid="task-create-team">
            <option value="">Choisir une équipe</option>
            <option v-for="team in teams" :key="team.id" :value="String(team.id)">{{ team.name }}</option>
          </select>
        </label>
        <p v-if="errors.team" role="alert" data-testid="task-create-error-team">{{ errors.team }}</p>
      </div>

      <div>
        <label>
          Type
          <select v-model="typeValue" data-testid="task-create-type">
            <option value="">Choisir un type</option>
            <option v-for="type in types" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
          </select>
        </label>
        <p v-if="errors.type" role="alert" data-testid="task-create-error-type">{{ errors.type }}</p>
      </div>

      <div data-testid="task-create-description">
        <span>Description</span>
        <RichTextEditor v-model="description" />
      </div>

      <div data-testid="task-create-dod">
        <span>Definition of done</span>
        <RichTextEditor v-model="dod" attachment-context="dod" />
      </div>

      <div>
        <label>
          Story points
          <input v-model="storyPointsText" type="number" step="any" data-testid="task-create-story-points" />
        </label>
        <p v-if="errors.storyPoints" role="alert" data-testid="task-create-error-story-points">
          {{ errors.storyPoints }}
        </p>
      </div>

      <p v-if="formError" role="alert" data-testid="task-create-error">{{ formError }}</p>

      <button type="submit" :disabled="submitting" data-testid="task-create-submit">Créer la tâche</button>
      <button type="button" data-testid="task-create-cancel" @click="closeForm">Annuler</button>
    </form>

    <p v-if="loadError" role="alert">{{ loadError }}</p>
    <div>
      <label>
        <input v-model="includeDone" type="checkbox" data-testid="backlog-include-done" />
        Afficher les tâches terminées
      </label>
      <label>
        <input v-model="includeInActiveSprint" type="checkbox" data-testid="backlog-include-active-sprint" />
        Afficher les tâches d'un sprint actif
      </label>
    </div>
    <ul v-if="tasks.length > 0">
      <li v-for="task in tasks" :key="task.id" data-testid="backlog-task" :data-task-id="task.id">
        <RouterLink :to="`/tasks/${task.id}`" data-testid="backlog-task-title">{{ task.title }}</RouterLink>
        <span data-testid="backlog-task-project">{{ task.project.name }}</span>
        <span data-testid="backlog-task-type">{{ task.type.name }}</span>
        <span data-testid="backlog-task-assignees">{{ task.assignees.map((a) => a.name).join(', ') }}</span>
        <span data-testid="backlog-task-story-points">{{ task.storyPoints ?? '' }}</span>
        <span data-testid="backlog-task-status">{{ STATUS_LABELS[task.status] }}</span>
        <span v-if="task.readyForWork && !task.blocked" data-testid="backlog-task-ready">Ready for work</span>
        <span v-if="task.blocked" data-testid="backlog-task-blocked">Blocked</span>
      </li>
    </ul>
  </section>
</template>
