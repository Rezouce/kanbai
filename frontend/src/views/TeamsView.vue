<script setup lang="ts">
import { computed, inject, onMounted, ref } from 'vue'
import ConfirmedAction from '../components/confirm/ConfirmedAction.vue'
import { consequencesOf } from '../components/confirm/sensitiveOperations'
import DeveloperBadge from '../components/developer/DeveloperBadge.vue'
import {
  addTeamMember,
  archiveTeam,
  createTeam,
  deleteTeam,
  fetchAssignableDevelopers,
  fetchManagedTeams,
  fetchTeamMembers,
  reactivateTeam,
  removeTeamMember,
  renameTeam,
  type ManagedTeam,
  type TeamMember,
} from '../api/teams'
import { RELOAD_TEAMS_KEY } from '../api/account'

const reloadShellTeams = inject<(() => Promise<void>) | null>(RELOAD_TEAMS_KEY, null)

const teams = ref<ManagedTeam[]>([])
const error = ref('')
const newName = ref('')
const renamingId = ref<number | null>(null)
const renameValue = ref('')

const openTeam = ref<ManagedTeam | null>(null)
const members = ref<TeamMember[]>([])
const assignable = ref<TeamMember[]>([])
const selectedCandidate = ref('')

const candidates = computed(() =>
  assignable.value.filter((developer) => !members.value.some((member) => member.id === developer.id)),
)

function message(e: unknown): string {
  return e instanceof Error ? e.message : 'Une erreur est survenue.'
}

async function reload(): Promise<void> {
  teams.value = await fetchManagedTeams()
  if (openTeam.value) {
    const openId = openTeam.value.id
    openTeam.value = teams.value.find((team) => team.id === openId) ?? null
  }
}

/** Runs a team change, shows a business error if any, and reloads the list either way. */
async function run(action: () => Promise<unknown>): Promise<boolean> {
  error.value = ''
  let ok = true
  try {
    await action()
  } catch (e) {
    error.value = message(e)
    ok = false
  }
  if (ok) {
    await reloadShellTeams?.()
  }
  try {
    await reload()
  } catch (e) {
    error.value = message(e)
  }
  return ok
}

async function create(): Promise<void> {
  if (await run(() => createTeam(newName.value))) {
    newName.value = ''
  }
}

function startRename(team: ManagedTeam): void {
  renamingId.value = team.id
  renameValue.value = team.name
}

async function submitRename(team: ManagedTeam): Promise<void> {
  if (await run(() => renameTeam(team.id, renameValue.value))) {
    renamingId.value = null
  }
}

async function loadMembers(): Promise<void> {
  if (!openTeam.value) {
    return
  }
  const [current, all] = await Promise.all([fetchTeamMembers(openTeam.value.id), fetchAssignableDevelopers()])
  members.value = current
  assignable.value = all
  selectedCandidate.value = ''
}

async function open(team: ManagedTeam): Promise<void> {
  openTeam.value = team
  error.value = ''
  try {
    await loadMembers()
  } catch (e) {
    error.value = message(e)
  }
}

async function changeMembers(action: (teamId: number) => Promise<unknown>): Promise<void> {
  if (!openTeam.value) {
    return
  }
  error.value = ''
  try {
    await action(openTeam.value.id)
    await loadMembers()
    await reloadShellTeams?.()
  } catch (e) {
    error.value = message(e)
  }
}

const addMember = () =>
  selectedCandidate.value === ''
    ? Promise.resolve()
    : changeMembers((teamId) => addTeamMember(teamId, Number(selectedCandidate.value)))
const removeMember = (developerId: number) => changeMembers((teamId) => removeTeamMember(teamId, developerId))

onMounted(async () => {
  try {
    await reload()
  } catch (e) {
    error.value = message(e)
  }
})
</script>

<template>
  <section data-testid="view-teams">
    <p v-if="error" data-testid="teams-error" role="alert">{{ error }}</p>

    <form @submit.prevent>
      <input v-model="newName" data-testid="team-create-name" aria-label="Nom de la nouvelle équipe" placeholder="Nom de l'équipe" />
      <button type="submit" data-testid="team-create-submit" @click.prevent="create">Créer l'équipe</button>
    </form>

    <ul>
      <li v-for="team in teams" :key="team.id" data-testid="team-row" :data-team-id="team.id">
        <template v-if="renamingId === team.id">
          <input v-model="renameValue" data-testid="team-rename-input" aria-label="Nouveau nom" @keydown.enter.prevent="submitRename(team)" />
          <button type="button" data-testid="team-rename-submit" @click="submitRename(team)">Enregistrer</button>
          <button type="button" @click="renamingId = null">Annuler</button>
        </template>
        <strong v-else data-testid="team-name">{{ team.name }}</strong>
        <em v-if="team.archived" data-testid="team-archived">(archivée)</em>
        <button type="button" data-testid="team-open" @click="open(team)">Ouvrir</button>
        <button type="button" data-testid="team-rename" @click="startRename(team)">Renommer</button>
        <ConfirmedAction
          v-if="team.actions.archive"
          trigger-label="Archiver"
          trigger-test-id="team-archive"
          :title="`Archiver l'équipe ${team.name} ?`"
          :consequences="consequencesOf('archive-team', { teamName: team.name })"
          confirm-label="Archiver l'équipe"
          :action="() => run(() => archiveTeam(team.id))"
        />
        <button v-if="team.actions.reactivate" type="button" data-testid="team-reactivate" @click="run(() => reactivateTeam(team.id))">Réactiver</button>
        <ConfirmedAction
          v-if="team.actions.delete"
          trigger-label="Supprimer"
          trigger-test-id="team-delete"
          :title="`Supprimer l'équipe ${team.name} ?`"
          :consequences="consequencesOf('delete-team', { teamName: team.name })"
          confirm-label="Supprimer l'équipe"
          :action="() => run(() => deleteTeam(team.id))"
        />
      </li>
    </ul>

    <section v-if="openTeam" data-testid="team-detail">
      <h3 data-testid="team-detail-name">Équipe {{ openTeam.name }}</h3>
      <ul>
        <li v-for="member in members" :key="member.id" data-testid="team-member" :data-developer-id="member.id">
          <DeveloperBadge :developer="member" /> ({{ member.email }})
          <button type="button" data-testid="team-member-remove" @click="removeMember(member.id)">Retirer</button>
        </li>
      </ul>
      <select v-model="selectedCandidate" data-testid="team-member-candidates" aria-label="Développeur à ajouter">
        <option value="">Choisir un développeur</option>
        <option v-for="developer in candidates" :key="developer.id" :value="String(developer.id)">{{ developer.name }}</option>
      </select>
      <button type="button" data-testid="team-member-add" @click="addMember">Ajouter</button>
    </section>
  </section>
</template>
