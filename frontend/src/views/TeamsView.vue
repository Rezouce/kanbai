<script setup lang="ts">
import { computed, inject, nextTick, onMounted, ref } from 'vue'
import AppIcon from '../components/ui/AppIcon.vue'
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
const detailPanel = ref<HTMLElement | null>(null)
const loadingMembers = ref(false)
const membersFailed = ref(false)
// Only the latest members request may fill the sheet (a slower answer for a previous team is dropped).
let membersRequest = 0

/** Active teams first, then archived ones, each group in alphabetical order. */
const orderedTeams = computed(() =>
  [...teams.value].sort(
    (a, b) => Number(a.archived) - Number(b.archived) || a.name.localeCompare(b.name, 'fr', { sensitivity: 'base' }),
  ),
)

const candidates = computed(() =>
  assignable.value.filter((developer) => !members.value.some((member) => member.id === developer.id)),
)

const candidatePlaceholder = computed(() => {
  if (loadingMembers.value) {
    return 'Chargement…'
  }
  if (membersFailed.value) {
    return 'Développeurs indisponibles'
  }
  return candidates.value.length > 0 ? 'Choisir un développeur…' : 'Tous les développeurs sont membres'
})

const memberCountLabel = computed(() =>
  members.value.length === 0 ? 'Aucun membre' : `${members.value.length} membre${members.value.length > 1 ? 's' : ''}`,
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
  const request = ++membersRequest
  try {
    const [current, all] = await Promise.all([fetchTeamMembers(openTeam.value.id), fetchAssignableDevelopers()])
    if (request !== membersRequest) {
      return
    }
    members.value = current
    assignable.value = all
    selectedCandidate.value = ''
    membersFailed.value = false
  } catch (e) {
    // The sheet must not claim the team is empty: it says the members could not be loaded.
    if (request === membersRequest) {
      membersFailed.value = true
    }
    throw e
  } finally {
    if (request === membersRequest) {
      loadingMembers.value = false
    }
  }
}

async function open(team: ManagedTeam): Promise<void> {
  openTeam.value = team
  error.value = ''
  // Nothing of the previously open team stays on screen while this one loads.
  members.value = []
  assignable.value = []
  selectedCandidate.value = ''
  membersFailed.value = false
  loadingMembers.value = true
  try {
    await loadMembers()
  } catch (e) {
    if (openTeam.value?.id === team.id) {
      error.value = message(e)
    }
  }
  // On a narrow screen the sheet sits below the list: bring it into view.
  await nextTick()
  detailPanel.value?.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' })
}

/**
 * A click anywhere on a team row selects it, the team name button included (its click bubbles up
 * here, so it goes through the same checks), except on the other controls (actions, rename form, prompts).
 */
function onRowClick(event: MouseEvent, team: ManagedTeam): void {
  const target = event.target as Element | null
  if (target?.closest('button:not(.team-row__main), a, input, select, textarea, form, [role="dialog"]')) {
    return
  }
  // The dimmed backdrop of a confirmation prompt is only a shadow: a click on it lands on the row
  // underneath, and must not select that team while the prompt is open.
  const list = (event.currentTarget as Element | null)?.parentElement
  if (list?.querySelector('[role="dialog"][aria-modal="true"]')) {
    return
  }
  void open(team)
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
  <section data-testid="view-teams" class="teams">
    <p v-if="error" data-testid="teams-error" role="alert">{{ error }}</p>

    <form class="teams__create" @submit.prevent>
      <input
        v-model="newName"
        class="teams__create-input"
        data-testid="team-create-name"
        aria-label="Nom de la nouvelle équipe"
        placeholder="Nom de la nouvelle équipe"
      />
      <button type="submit" data-testid="team-create-submit" @click.prevent="create">
        <AppIcon name="plus" :size="14" />Créer l'équipe
      </button>
    </form>

    <div class="teams__layout">
      <div class="teams__list-column">
        <h2 class="teams__heading">
          Équipes <span class="teams__count">{{ teams.length }}</span>
        </h2>
        <p v-if="teams.length === 0" class="teams__empty">Aucune équipe pour l'instant. Créez la première ci-dessus.</p>
        <ul v-else class="teams__list">
          <li
            v-for="team in orderedTeams"
            :key="team.id"
            class="team-row"
            :class="{ 'team-row--open': openTeam?.id === team.id, 'team-row--archived': team.archived }"
            data-testid="team-row"
            :data-team-id="team.id"
            @click="onRowClick($event, team)"
          >
            <form v-if="renamingId === team.id" class="team-row__rename" @submit.prevent="submitRename(team)">
              <input v-model="renameValue" data-testid="team-rename-input" aria-label="Nouveau nom" @keydown.enter.prevent="submitRename(team)" />
              <button type="button" class="btn-primary" data-testid="team-rename-submit" @click="submitRename(team)">Enregistrer</button>
              <button type="button" class="btn-ghost" @click="renamingId = null">Annuler</button>
            </form>
            <button
              v-else
              type="button"
              class="team-row__main"
              data-testid="team-open"
              :aria-pressed="openTeam?.id === team.id"
              :title="`Voir les membres de ${team.name}`"
            >
              <span class="team-row__icon" aria-hidden="true"><AppIcon name="teams" :size="16" /></span>
              <strong class="team-row__name" data-testid="team-name">{{ team.name }}</strong>
              <em v-if="team.archived" class="pill" data-testid="team-archived">archivée</em>
            </button>
            <div class="team-row__actions">
              <button v-if="renamingId !== team.id" type="button" class="icon-btn" title="Renommer" data-testid="team-rename" @click="startRename(team)">
                <AppIcon name="edit" /><span class="visually-hidden">Renommer</span>
              </button>
              <ConfirmedAction
                v-if="team.actions.archive"
                trigger-label="Archiver"
                trigger-icon="archive"
                trigger-class="icon-btn"
                trigger-test-id="team-archive"
                :title="`Archiver l'équipe ${team.name} ?`"
                :consequences="consequencesOf('archive-team', { teamName: team.name })"
                confirm-label="Archiver l'équipe"
                :action="() => run(() => archiveTeam(team.id))"
              />
              <button v-if="team.actions.reactivate" type="button" class="icon-btn" title="Réactiver" data-testid="team-reactivate" @click="run(() => reactivateTeam(team.id))">
                <AppIcon name="restore" /><span class="visually-hidden">Réactiver</span>
              </button>
              <ConfirmedAction
                v-if="team.actions.delete"
                trigger-label="Supprimer"
                trigger-icon="trash"
                trigger-class="icon-btn icon-btn--danger"
                trigger-test-id="team-delete"
                :title="`Supprimer l'équipe ${team.name} ?`"
                :consequences="consequencesOf('delete-team', { teamName: team.name })"
                confirm-label="Supprimer l'équipe"
                :action="() => run(() => deleteTeam(team.id))"
              />
            </div>
          </li>
        </ul>
      </div>

      <section v-if="openTeam" ref="detailPanel" class="team-detail" data-testid="team-detail" aria-labelledby="team-detail-title">
        <header class="team-detail__header">
          <div>
            <h3 id="team-detail-title" class="team-detail__title" data-testid="team-detail-name">Équipe {{ openTeam.name }}</h3>
            <p class="team-detail__subtitle">{{ loadingMembers ? 'Chargement…' : membersFailed ? 'Membres indisponibles' : memberCountLabel }}</p>
          </div>
          <button type="button" class="btn-ghost" data-testid="team-detail-close" @click="openTeam = null">Fermer</button>
        </header>

        <p v-if="loadingMembers" class="team-detail__empty" data-testid="team-detail-loading">Chargement des membres…</p>
        <p v-else-if="membersFailed" class="team-detail__empty" data-testid="team-detail-failed">Impossible de charger les membres de cette équipe.</p>
        <ul v-else-if="members.length > 0" class="team-detail__members">
          <li v-for="member in members" :key="member.id" class="member-row" data-testid="team-member" :data-developer-id="member.id">
            <DeveloperBadge :developer="member" />
            <span class="member-row__email">{{ member.email }}</span>
            <button type="button" class="btn-ghost member-row__remove" data-testid="team-member-remove" @click="removeMember(member.id)">Retirer</button>
          </li>
        </ul>
        <p v-else class="team-detail__empty">Aucun membre dans cette équipe.</p>

        <form class="team-detail__add" @submit.prevent="addMember">
          <select v-model="selectedCandidate" data-testid="team-member-candidates" aria-label="Développeur à ajouter" :disabled="loadingMembers || membersFailed">
            <option value="">{{ candidatePlaceholder }}</option>
            <option v-for="developer in candidates" :key="developer.id" :value="String(developer.id)">{{ developer.name }}</option>
          </select>
          <button type="submit" data-testid="team-member-add" :disabled="selectedCandidate === ''" @click.prevent="addMember">
            <AppIcon name="plus" :size="14" />Ajouter
          </button>
        </form>
      </section>
      <p v-else-if="teams.length > 0" class="team-detail team-detail--placeholder">Choisissez une équipe pour voir et gérer ses membres.</p>
    </div>
  </section>
</template>

<style scoped>
.teams__create {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  padding: 14px 16px;
  margin-bottom: 20px;
}
.teams__create-input {
  flex: 1 1 240px;
  max-width: 420px;
}

.teams__layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(300px, 420px);
  gap: 20px;
  align-items: start;
}

.teams__heading {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.04em;
  margin: 0 0 10px;
}
.teams__count {
  font-size: 11px;
  line-height: 18px;
  padding: 0 7px;
  border-radius: 999px;
  background: var(--surface-hover);
  color: var(--text-secondary);
  letter-spacing: 0;
}
.teams__empty {
  color: var(--text-muted);
  background: var(--surface);
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-card);
  padding: 20px;
  text-align: center;
}

.teams__list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.team-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  padding: 10px 12px 10px 14px;
  cursor: pointer;
  transition: border-color 0.12s ease, box-shadow 0.12s ease, background-color 0.12s ease;
}
/* The confirmation prompt is rendered inside the row: no hover look nor pointer over it. */
.team-row:hover:not(:has([role='dialog'])) {
  border-color: var(--border-strong);
  background: var(--surface-hover);
}
.team-row [role='dialog'] {
  cursor: auto;
}
.team-row--open,
.team-row--open:hover {
  border-color: var(--accent);
  background: var(--accent-soft);
  box-shadow: 0 0 0 1px var(--accent);
}
.team-row--open .team-row__name {
  color: var(--accent-text);
}
.team-row__main {
  display: flex;
  align-items: center;
  justify-content: flex-start;
  gap: 10px;
  min-height: 0;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  text-align: left;
  color: inherit;
  flex: 1 1 180px;
  min-width: 0;
}
.team-row__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  border-radius: var(--radius);
  background: var(--tint-blue-bg);
  color: var(--tint-blue-fg);
  flex: none;
}
.team-row--archived .team-row__icon {
  background: var(--surface-hover);
  color: var(--text-muted);
}
.team-row--archived .team-row__name {
  color: var(--text-secondary);
}
.team-row__name {
  font-weight: 600;
  overflow-wrap: anywhere;
}
.team-row em.pill {
  font-style: normal;
}
.team-row__rename {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  flex: 1 1 260px;
}
.team-row__rename input {
  flex: 1 1 160px;
}
.team-row__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 2px;
}
.team-row__main:hover:not(:disabled) {
  background: transparent;
}
.team-row__main:active:not(:disabled) {
  transform: none;
}
.team-row__actions :deep(.icon-btn) {
  width: 30px;
  min-height: 30px;
  padding: 0;
  border-color: transparent;
  background: transparent;
  color: var(--text-secondary);
}
.team-row__actions :deep(.icon-btn:hover:not(:disabled)) {
  background: var(--surface-hover);
  color: var(--text);
}
.team-row__actions :deep(.icon-btn--danger:hover:not(:disabled)) {
  background: var(--danger-soft);
  color: var(--danger-text);
}

.team-detail {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  padding: 16px 18px;
  position: sticky;
  top: 16px;
  margin: 0;
}
.team-detail--placeholder {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 140px;
  text-align: center;
  color: var(--text-muted);
  background: transparent;
  border-style: dashed;
  border-color: var(--border-strong);
}
.team-detail__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}
.team-detail__title {
  margin: 0 0 2px;
  font-size: 16px;
}
.team-detail__subtitle {
  margin: 0;
  font-size: 12px;
  color: var(--text-muted);
}
.team-detail__header .btn-ghost {
  min-height: 28px;
  font-size: 12px;
  color: var(--text-secondary);
}

.team-detail__members {
  list-style: none;
  padding: 0;
  margin: 0 0 14px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
}
.member-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  column-gap: 10px;
  padding: 8px 8px 8px 12px;
}
.member-row + .member-row {
  border-top: 1px solid var(--border);
}
.member-row :deep(.developer-badge) {
  justify-self: start;
}
.member-row :deep(.developer-badge__name) {
  font-weight: 500;
}
.member-row__email {
  grid-column: 1;
  padding-left: 30px;
  min-width: 0;
  font-size: 12px;
  color: var(--text-muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.member-row__remove {
  grid-column: 2;
  grid-row: 1 / span 2;
  min-height: 26px;
  padding: 0 8px;
  font-size: 12px;
  color: var(--text-secondary);
}
.member-row__remove:hover:not(:disabled) {
  color: var(--danger-text);
  background: var(--danger-soft);
}
.team-detail__empty {
  color: var(--text-muted);
  font-size: 13px;
  padding: 14px;
  margin: 0 0 14px;
  text-align: center;
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius);
}

.team-detail__add {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding-top: 14px;
  border-top: 1px solid var(--border);
}
.team-detail__add select {
  flex: 1 1 180px;
  min-width: 0;
}

@media (max-width: 900px) {
  .teams__layout {
    grid-template-columns: minmax(0, 1fr);
  }
  .team-detail {
    position: static;
  }
  .team-detail--placeholder {
    display: none;
  }
}
</style>
