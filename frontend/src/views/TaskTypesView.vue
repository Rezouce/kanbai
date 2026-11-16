<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { fetchCurrentDeveloper, fetchTeams, type TeamSummary } from '../api/account'
import { fetchTeamMembers } from '../api/teams'
import { consequencesOf } from '../components/confirm/sensitiveOperations'
import {
  associateTaskType,
  createTaskType,
  deleteTaskType,
  dissociateTaskType,
  fetchDeletionImpact,
  fetchTaskTypes,
  fetchTeamTaskTypes,
  renameTaskType,
  TaskTypeApiError,
  updateTeamRules,
  type DeletionImpact,
  type ReassignmentScope,
  type TaskType,
} from '../api/taskTypes'

interface RuleRow {
  taskType: TaskType
  requiredApprovals: number
  storyPointsRequired: boolean
}

const types = ref<TaskType[]>([])
const error = ref('')

function fail(caught: unknown): void {
  error.value = caught instanceof Error ? caught.message : 'La requête a échoué.'
}

const sortByName = (a: { name: string }, b: { name: string }) => a.name.localeCompare(b.name)

async function loadTypes(): Promise<void> {
  types.value = (await fetchTaskTypes()).sort(sortByName)
}

// --- Global list, creation, rename ---
const newName = ref('')
const renamingId = ref<number | null>(null)
const renameValue = ref('')

async function create(): Promise<void> {
  error.value = ''
  try {
    await createTaskType(newName.value)
    newName.value = ''
    await loadTypes()
  } catch (caught) {
    fail(caught)
  }
}

function startRename(type: TaskType): void {
  renamingId.value = type.id
  renameValue.value = type.name
}

async function rename(type: TaskType): Promise<void> {
  error.value = ''
  try {
    await renameTaskType(type.id, renameValue.value)
    renamingId.value = null
    await loadTypes()
    await loadTeamTypes()
  } catch (caught) {
    fail(caught)
  }
}

// --- Global deletion ---
const deletion = ref<{ type: TaskType; impact: DeletionImpact } | null>(null)
const deletionReplacement = ref('')

const deletionNeedsReplacement = computed(
  () => deletion.value !== null && deletion.value.impact.taskCount > 0,
)
const deletionCandidates = computed(() => types.value.filter((type) => type.id !== deletion.value?.type.id))

async function askDeletion(type: TaskType): Promise<void> {
  error.value = ''
  try {
    const impact = await fetchDeletionImpact(type.id)
    deletionReplacement.value = ''
    deletion.value = { type, impact }
  } catch (caught) {
    fail(caught)
  }
}

async function confirmDeletion(): Promise<void> {
  if (!deletion.value) return
  error.value = ''
  try {
    await deleteTaskType(
      deletion.value.type.id,
      deletionNeedsReplacement.value ? Number(deletionReplacement.value) : undefined,
    )
    deletion.value = null
    await loadTypes()
    await loadTeamTypes()
  } catch (caught) {
    fail(caught)
  }
}

// --- Team part ---
const teams = ref<TeamSummary[]>([])
const teamId = ref<number | null>(null)
const teamRows = ref<RuleRow[]>([])
const isMember = ref(false)
const candidateId = ref('')
const selectedTeamArchived = computed(() => teams.value.find((team) => team.id === teamId.value)?.archived === true)
const currentDeveloperId = ref<number | null>(null)

const candidates = computed(() =>
  types.value.filter((type) => !teamRows.value.some((row) => row.taskType.id === type.id)),
)

async function loadTeamTypes(): Promise<void> {
  if (teamId.value === null) return
  teamRows.value = (await fetchTeamTaskTypes(teamId.value)).map((item) => ({
    taskType: item.taskType,
    requiredApprovals: item.requiredApprovals,
    storyPointsRequired: item.storyPointsRequired,
  }))
}

async function chooseTeam(event: Event): Promise<void> {
  const value = (event.target as HTMLSelectElement).value
  error.value = ''
  teamRows.value = []
  candidateId.value = ''
  dissociation.value = null
  isMember.value = false
  if (value === '') {
    teamId.value = null
    return
  }
  const id = Number(value)
  teamId.value = id
  try {
    const [, members] = await Promise.all([loadTeamTypes(), fetchTeamMembers(id)])
    isMember.value = currentDeveloperId.value !== null && members.some((m) => m.id === currentDeveloperId.value)
  } catch (caught) {
    fail(caught)
  }
}

async function saveRules(row: RuleRow): Promise<void> {
  error.value = ''
  if ((row.requiredApprovals as unknown) === '' || row.requiredApprovals === null || row.requiredApprovals === undefined) {
    error.value = "Veuillez renseigner le nombre d'approbations."
    return
  }
  const approvals = Number(row.requiredApprovals)
  if (!Number.isInteger(approvals) || approvals < 0) {
    error.value = "Le nombre d'approbations doit être un entier positif ou nul."
    return
  }
  try {
    await updateTeamRules(teamId.value!, row.taskType.id, {
      requiredApprovals: approvals,
      storyPointsRequired: row.storyPointsRequired,
    })
  } catch (caught) {
    fail(caught)
  }
}

async function associate(): Promise<void> {
  if (candidateId.value === '' || teamId.value === null) return
  error.value = ''
  try {
    await associateTaskType(teamId.value, Number(candidateId.value))
    candidateId.value = ''
    await loadTeamTypes()
  } catch (caught) {
    fail(caught)
  }
}

// --- Dissociation ---
const dissociation = ref<{ type: TaskType; message: string; taskCount?: number } | null>(null)
const dissociationReplacement = ref('')
const dissociationScope = ref<ReassignmentScope | ''>('')

const dissociationCandidates = computed(() =>
  teamRows.value.map((row) => row.taskType).filter((type) => type.id !== dissociation.value?.type.id),
)

const dissociationConsequences = computed(() => {
  if (!dissociation.value || dissociationReplacement.value === '' || dissociationScope.value === '') return []
  const replacement = types.value.find((type) => type.id === Number(dissociationReplacement.value))
  return consequencesOf('reassign-type', {
    typeName: dissociation.value.type.name,
    replacementName: replacement?.name,
    scope: dissociationScope.value,
    // The count covers every task of the team (Done included): only announced for the full scope.
    taskCount: dissociationScope.value === 'all' ? dissociation.value.taskCount : undefined,
  })
})

const deletionConsequences = computed(() => {
  if (!deletion.value || !deletionNeedsReplacement.value || deletionReplacement.value === '') return []
  const replacement = types.value.find((type) => type.id === Number(deletionReplacement.value))
  return consequencesOf('reassign-type', {
    typeName: deletion.value.type.name,
    replacementName: replacement?.name,
    taskCount: deletion.value.impact.taskCount,
  })
})

// Tasks of the team using the type, announced by the reassignment (unknown if the impact cannot be read).
async function teamTaskCount(typeId: number): Promise<number | undefined> {
  try {
    const impact = await fetchDeletionImpact(typeId)
    return impact.teams.find((team) => team.id === teamId.value)?.taskCount
  } catch {
    return undefined
  }
}

async function dissociate(type: TaskType): Promise<void> {
  error.value = ''
  try {
    await dissociateTaskType(teamId.value!, type.id)
    await loadTeamTypes()
  } catch (caught) {
    if (caught instanceof TaskTypeApiError && caught.status === 409) {
      const taskCount = await teamTaskCount(type.id)
      dissociationReplacement.value = ''
      dissociationScope.value = ''
      dissociation.value = { type, message: caught.message, taskCount }
      return
    }
    fail(caught)
  }
}

async function confirmDissociation(): Promise<void> {
  if (!dissociation.value || dissociationScope.value === '') return
  error.value = ''
  try {
    await dissociateTaskType(teamId.value!, dissociation.value.type.id, {
      replacementTaskTypeId: Number(dissociationReplacement.value),
      scope: dissociationScope.value,
    })
    dissociation.value = null
    await loadTeamTypes()
  } catch (caught) {
    fail(caught)
  }
}

onMounted(async () => {
  try {
    const [, allTeams, developer] = await Promise.all([loadTypes(), fetchTeams({ includeArchived: true }), fetchCurrentDeveloper()])
    teams.value = allTeams
    currentDeveloperId.value = developer?.id ?? null
  } catch (caught) {
    fail(caught)
  }
})
</script>

<template>
  <section data-testid="view-task-types">
    <p v-if="error" data-testid="task-types-error" role="alert">{{ error }}</p>

    <form @submit.prevent="create">
      <label>
        Nouveau type
        <input v-model="newName" data-testid="task-type-create-name" type="text" />
      </label>
      <button type="button" data-testid="task-type-create-submit" @click="create">Créer</button>
    </form>

    <ul>
      <li v-for="type in types" :key="type.id" data-testid="task-type-row" :data-task-type-id="type.id">
        <span data-testid="task-type-name">{{ type.name }}</span>
        <template v-if="renamingId === type.id">
          <input v-model="renameValue" data-testid="task-type-rename-input" type="text" />
          <button type="button" data-testid="task-type-rename-submit" @click="rename(type)">Enregistrer</button>
          <button type="button" @click="renamingId = null">Annuler</button>
        </template>
        <template v-else>
          <button type="button" data-testid="task-type-rename" @click="startRename(type)">Renommer</button>
          <button type="button" data-testid="task-type-delete" @click="askDeletion(type)">Supprimer</button>
        </template>
      </li>
    </ul>

    <div v-if="deletion" data-testid="task-type-deletion-dialog" role="dialog" aria-modal="true">
      <h3>Supprimer le type « {{ deletion.type.name }} »</h3>
      <p data-testid="task-type-deletion-task-count">
        {{ deletion.impact.taskCount }} tâche(s) utilisent ce type<template v-if="deletion.impact.taskCount > 0"> : toutes seront réaffectées au type de remplacement</template>.
      </p>
      <template v-if="deletion.impact.teams.length > 0">
        <p data-testid="task-type-deletion-dissociation">
          <template v-if="deletionNeedsReplacement">
            Équipes concernées (le type sera dissocié des équipes auxquelles il est associé ; le type de remplacement sera
            associé à toutes ces équipes) :
          </template>
          <template v-else>Équipes concernées : le type sera dissocié de ces équipes.</template>
        </p>
        <ul>
          <li
            v-for="team in deletion.impact.teams"
            :key="team.id"
            data-testid="task-type-deletion-team"
            :data-team-id="team.id"
          >
            {{ team.name }}<template v-if="!team.associated"> (non associée)</template> :
            <span data-testid="task-type-deletion-team-task-count">{{ team.taskCount }} tâche(s)</span>
          </li>
        </ul>
      </template>
      <label v-if="deletionNeedsReplacement">
        Type de remplacement
        <select v-model="deletionReplacement" data-testid="task-type-deletion-replacement">
          <option value=""></option>
          <option v-for="type in deletionCandidates" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
        </select>
      </label>
      <ul v-if="deletionConsequences.length > 0">
        <li v-for="(line, index) in deletionConsequences" :key="index" data-testid="reassign-type-consequence">{{ line }}</li>
      </ul>
      <button
        type="button"
        data-testid="task-type-deletion-confirm"
        :disabled="deletionNeedsReplacement && deletionReplacement === ''"
        @click="confirmDeletion"
      >
        Supprimer
      </button>
      <button type="button" data-testid="task-type-deletion-cancel" @click="deletion = null">Annuler</button>
    </div>

    <h2>Types par équipe</h2>
    <label>
      Équipe
      <select data-testid="team-task-types-team" @change="chooseTeam">
        <option value=""></option>
        <option v-for="team in teams" :key="team.id" :value="String(team.id)" :data-archived="team.archived ? 'true' : undefined">{{ team.name }}<template v-if="team.archived"> (archivée)</template></option>
      </select>
    </label>

    <template v-if="teamId !== null">
      <p data-testid="team-task-types-defaults">
        Règles par défaut d'une nouvelle association : 2 approbations, points d'effort obligatoires.
      </p>
      <p v-if="selectedTeamArchived" data-testid="team-task-types-archived">
        Équipe archivée : règles et dissociation possibles, aucune nouvelle association.
      </p>
      <p v-if="!isMember" data-testid="team-task-types-not-member">
        Seuls les membres de l'équipe peuvent associer ou dissocier ses types.
      </p>

      <ul>
        <li v-for="row in teamRows" :key="row.taskType.id" data-testid="team-task-type-row" :data-task-type-id="row.taskType.id">
          <span data-testid="team-task-type-name">{{ row.taskType.name }}</span>
          <label>
            Approbations
            <input v-model.number="row.requiredApprovals" data-testid="team-task-type-approvals" type="number" min="0" />
          </label>
          <label>
            <input v-model="row.storyPointsRequired" data-testid="team-task-type-story-points" type="checkbox" />
            Points d'effort obligatoires
          </label>
          <button type="button" data-testid="team-task-type-save-rules" @click="saveRules(row)">Enregistrer</button>
          <button v-if="isMember" type="button" data-testid="team-task-type-dissociate" @click="dissociate(row.taskType)">
            Dissocier
          </button>
        </li>
      </ul>

      <div v-if="isMember && !selectedTeamArchived">
        <select v-model="candidateId" data-testid="team-task-type-candidates">
          <option value=""></option>
          <option v-for="type in candidates" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
        </select>
        <button type="button" data-testid="team-task-type-associate" @click="associate">Associer</button>
      </div>
    </template>

    <div v-if="dissociation" data-testid="dissociation-dialog" role="dialog" aria-modal="true">
      <h3>Dissocier « {{ dissociation.type.name }} »</h3>
      <p>{{ dissociation.message }}</p>
      <label>
        Type de remplacement
        <select v-model="dissociationReplacement" data-testid="dissociation-replacement">
          <option value=""></option>
          <option v-for="type in dissociationCandidates" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
        </select>
      </label>
      <fieldset>
        <legend>Tâches à réaffecter</legend>
        <label>
          <input v-model="dissociationScope" data-testid="dissociation-scope-all" type="radio" value="all" />
          Toutes les tâches
        </label>
        <label>
          <input v-model="dissociationScope" data-testid="dissociation-scope-unfinished" type="radio" value="unfinished" />
          Tâches non terminées
        </label>
      </fieldset>
      <ul v-if="dissociationConsequences.length > 0">
        <li v-for="(line, index) in dissociationConsequences" :key="index" data-testid="reassign-type-consequence">{{ line }}</li>
      </ul>
      <button
        type="button"
        data-testid="dissociation-confirm"
        :disabled="dissociationReplacement === '' || dissociationScope === ''"
        @click="confirmDissociation"
      >
        Dissocier
      </button>
      <button type="button" data-testid="dissociation-cancel" @click="dissociation = null">Annuler</button>
    </div>
  </section>
</template>
