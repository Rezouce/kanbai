<script setup lang="ts">
import { computed, inject, ref, watch, type Ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { closingViolationLabel } from '../components/sprint/closingEntry'
import { announceClosedSprint } from '../components/sprint/closedSprintNotice'
import { apiErrorLabel } from '../components/display/frenchDisplay'
import SprintClosingPreparation from '../components/sprint/SprintClosingPreparation.vue'
import ConfirmedAction from '../components/confirm/ConfirmedAction.vue'
import { consequencesOf } from '../components/confirm/sensitiveOperations'
import AppIcon from '../components/ui/AppIcon.vue'
import { closeSprint, fetchSprintClosing, validateSprintClosing, type SprintClosingEntry, type SprintClosingItem } from '../api/sprints'
import type { Task } from '../api/tasks'
import { SELECTED_TEAM_ID_KEY } from '../api/account'

/**
 * Closing page of the active sprint of a team (TASK 101), on its own route
 * (/teams/{id}/sprint-closing): the closing entries, the server check, then the final confirmed
 * closing. « Retour » and a successful closing go back to the backlog, which announces the
 * closed sprint (closedSprintNotice).
 */
const route = useRoute()
const router = useRouter()

const teamId = computed(() => Number(route.params.id))

const closing = ref<{ teamId: number; sprintName: string; items: SprintClosingItem<Task>[] } | null>(null)
const closingEntries = ref<SprintClosingEntry[] | null>(null)
const closingError = ref('')
const closingViolations = ref<string[]>([])
const loading = ref(false)
/** Incremented at each edit of the closing page (TASK 146): a check answered after an edit is stale. */
let closingRevision = 0
let loadRequest = 0

// TASK 175: rule results of the server for the entries displayed (last closing-validation answered).
const closingChecks = ref<{ taskId: number; violations: string[]; storyPointsModified: boolean; revisedTotalStoryPoints: number | null }[] | null>(null)

function checksOf(validation: Awaited<ReturnType<typeof validateSprintClosing<Task>>>) {
  return validation.items.map((item) => ({
    taskId: item.task.id,
    violations: item.violations,
    storyPointsModified: item.storyPointsModified,
    revisedTotalStoryPoints: item.revisedTotalStoryPoints,
  }))
}

async function load(id: number): Promise<void> {
  const request = ++loadRequest
  closingRevision++
  closing.value = null
  closingEntries.value = null
  closingChecks.value = null
  closingError.value = ''
  closingViolations.value = []
  loading.value = true
  try {
    const page = await fetchSprintClosing<Task>(id)
    if (request === loadRequest) {
      closing.value = { teamId: id, sprintName: page.sprint.name, items: page.items }
    }
  } catch (e) {
    if (request === loadRequest) {
      closingError.value = apiErrorLabel(e, 'Impossible de charger la clôture du sprint.')
    }
  } finally {
    if (request === loadRequest) {
      loading.value = false
    }
  }
}

watch(teamId, (id) => void load(id), { immediate: true })

// TASK 186: the closing page does not follow a team change in the header: back to the new team's backlog.
const shellTeamId = inject<Ref<number | null> | null>(SELECTED_TEAM_ID_KEY, null)
if (shellTeamId !== null) {
  watch(shellTeamId, (id) => {
    if (id !== teamId.value) {
      back()
    }
  })
}

/**
 * TASK 146: an edit of the entries invalidates the previous check (the final button disappears).
 * TASK 175: the server checks the new entries (SprintClosingRule); the previous checks stay shown
 * until its answer, an answer older than the last edit being ignored.
 */
async function closingEdited(entries: SprintClosingEntry[]): Promise<void> {
  const revision = ++closingRevision
  closingEntries.value = null
  if (closing.value === null) {
    return
  }
  try {
    const validation = await validateSprintClosing<Task>(closing.value.teamId, entries)
    if (revision === closingRevision) {
      closingChecks.value = checksOf(validation)
      // TASK 186: a successful check of the edit clears the previous closing errors.
      closingError.value = ''
      closingViolations.value = []
    }
  } catch (e) {
    if (revision === closingRevision) {
      closingError.value = apiErrorLabel(e, 'La vérification de la clôture a échoué.')
    }
  }
}

async function checkClosing(entries: SprintClosingEntry[]): Promise<void> {
  if (closing.value === null) {
    return
  }
  closingError.value = ''
  closingViolations.value = []
  closingEntries.value = null
  const revision = closingRevision
  try {
    const validation = await validateSprintClosing<Task>(closing.value.teamId, entries)
    if (revision !== closingRevision) {
      // Edited while the check was in progress: these entries are no longer the displayed ones.
      return
    }
    closingChecks.value = checksOf(validation)
    if (validation.canClose) {
      closingEntries.value = entries
    } else {
      closingError.value = 'La page de clôture comporte des erreurs.'
      closingViolations.value = validation.items.flatMap((item) =>
        item.violations.map((violation) => `${item.task.title} : ${closingViolationLabel(violation)}`),
      )
    }
  } catch (e) {
    closingError.value = apiErrorLabel(e, 'La vérification de la clôture a échoué.')
  }
}

/** Consequences of the definitive closing (TASK 107): the Done tasks versus the others. */
function closingConsequences(page: { sprintName: string; items: SprintClosingItem<Task>[] }): string[] {
  const doneTaskCount = page.items.filter((entry) => entry.task.status === 'done').length
  return consequencesOf('close-sprint', {
    sprintName: page.sprintName,
    doneTaskCount,
    remainingTaskCount: page.items.length - doneTaskCount,
  })
}

async function finalizeClosing(): Promise<void> {
  const page = closing.value
  const entries = closingEntries.value
  if (page === null || entries === null) {
    return
  }
  let sprint: Awaited<ReturnType<typeof closeSprint>>
  try {
    sprint = await closeSprint(page.teamId, entries)
  } catch (e) {
    // Rejects with the French label: the confirmation prompt (ConfirmedAction) shows it.
    throw new Error(apiErrorLabel(e, 'La clôture du sprint a échoué.'))
  }
  announceClosedSprint(sprint.name)
  await router.push({ name: 'backlog' })
}

function back(): void {
  void router.push({ name: 'backlog' })
}

/** Figures of the sprint shown above the table. */
const summary = computed(() => {
  const items = closing.value?.items ?? []
  const sum = (values: (number | null)[]) => values.reduce<number>((total, value) => total + (value ?? 0), 0)
  return {
    tasks: items.length,
    done: items.filter((entry) => entry.task.status === 'done').length,
    planned: sum(items.map((entry) => entry.plannedStoryPoints)),
    initial: sum(items.map((entry) => entry.initialTotalStoryPoints)),
  }
})

/** Where the user is: 1 = entering and checking the points, 2 = the server agreed, closing offered. */
const step = computed(() => (closingEntries.value === null ? 1 : 2))
</script>

<template>
  <section class="sprint-closing" data-testid="view-sprint-closing">
    <button type="button" class="btn-ghost sprint-closing__leave" data-testid="sprint-closing-leave" @click="back">
      <AppIcon name="backlog" />Retour au backlog
    </button>

    <header class="sprint-closing__header">
      <p class="sprint-closing__eyebrow">Clôture du sprint</p>
      <h1>{{ closing?.sprintName ?? 'Clôture du sprint' }}</h1>
      <dl v-if="closing !== null" class="sprint-closing__summary">
        <div><dt>Tâches</dt><dd>{{ summary.tasks }}</dd></div>
        <div><dt>Terminées</dt><dd>{{ summary.done }}</dd></div>
        <div><dt>Story points prévus</dt><dd>{{ summary.planned }}</dd></div>
        <div><dt>Total initial</dt><dd>{{ summary.initial }}</dd></div>
      </dl>
    </header>

    <p v-if="loading && closing === null" class="muted">Chargement…</p>

    <ol v-if="closing !== null" class="sprint-closing__steps">
      <li :class="{ 'is-current': step === 1, 'is-done': step > 1 }">
        <span class="sprint-closing__step-number" aria-hidden="true">{{ step > 1 ? '✓' : '1' }}</span>
        Saisir les story points réalisés et restants, puis vérifier
      </li>
      <li :class="{ 'is-current': step === 2 }">
        <span class="sprint-closing__step-number" aria-hidden="true">2</span>
        Terminer le sprint (définitif)
      </li>
    </ol>

    <div v-if="closingError || closingViolations.length > 0" class="sprint-closing__alerts">
      <p v-if="closingError" role="alert" data-testid="sprint-closing-error">{{ closingError }}</p>
      <ul v-if="closingViolations.length > 0" role="alert" data-testid="sprint-closing-violations">
        <li v-for="violation in closingViolations" :key="violation">{{ violation }}</li>
      </ul>
    </div>
    <p v-if="closingEntries !== null" class="sprint-closing__ready" data-testid="sprint-closing-ready">
      Vérification réussie : le sprint peut être terminé.
    </p>

    <div v-if="closing !== null" class="sprint-closing__panel" data-testid="sprint-closing-panel">
      <SprintClosingPreparation
        :items="closing.items.map((entry) => ({ id: entry.task.id, title: entry.task.title, assignees: entry.task.assignees, status: entry.task.status, plannedStoryPoints: entry.plannedStoryPoints, initialTotalStoryPoints: entry.initialTotalStoryPoints }))"
        :checks="closingChecks"
        :verified="closingEntries !== null"
        @back="back"
        @submit="checkClosing"
        @change="closingEdited"
      >
        <template #actions>
          <ConfirmedAction
            v-if="closingEntries !== null"
            class="sprint-closing__final"
            trigger-label="Terminer sprint"
            trigger-test-id="sprint-close-final"
            title="Terminer le sprint"
            :consequences="closingConsequences(closing)"
            confirm-label="Terminer le sprint"
            :action="finalizeClosing"
          />
        </template>
      </SprintClosingPreparation>
    </div>
  </section>
</template>

<style scoped>
.sprint-closing {
  max-width: 1100px;
}
.sprint-closing__leave {
  margin: 0 0 8px -10px;
  color: var(--text-secondary);
}
.sprint-closing__header {
  margin-bottom: 20px;
}
.sprint-closing__eyebrow {
  margin: 0 0 2px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--text-muted);
}
.sprint-closing__header h1 {
  font-size: 24px;
  margin: 0 0 16px;
}
.sprint-closing__summary {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
  margin: 0;
}
.sprint-closing__summary > div {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  padding: 10px 14px;
}
.sprint-closing__summary dt {
  font-size: 12px;
  color: var(--text-secondary);
}
.sprint-closing__summary dd {
  margin: 2px 0 0;
  font-size: 20px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.sprint-closing__steps {
  list-style: none;
  padding: 0;
  margin: 0 0 16px;
  display: flex;
  flex-wrap: wrap;
  gap: 8px 24px;
  font-size: 13px;
  color: var(--text-muted);
}
.sprint-closing__steps li {
  display: flex;
  align-items: center;
  gap: 8px;
}
.sprint-closing__steps li.is-current {
  color: var(--text);
  font-weight: 500;
}
.sprint-closing__steps li.is-done {
  color: var(--success-text);
}
.sprint-closing__step-number {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  background: var(--surface-hover);
  color: var(--text-secondary);
}
.is-current .sprint-closing__step-number {
  background: var(--accent);
  color: var(--on-accent);
}
.is-done .sprint-closing__step-number {
  background: var(--success-soft);
  color: var(--success-text);
}
.sprint-closing__alerts {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-bottom: 16px;
}
.sprint-closing__alerts p,
.sprint-closing__alerts ul {
  margin: 0;
}
.sprint-closing__alerts ul {
  padding-left: 28px;
}
.sprint-closing__ready {
  color: var(--success-text);
  background: var(--success-soft);
  border-radius: var(--radius);
  padding: 8px 12px;
  font-size: 13px;
  margin-bottom: 16px;
}

/* The final action stands out (definitive); its confirmation is a modal dialog over the page. */
.sprint-closing__final :deep([data-testid='sprint-close-final']),
.sprint-closing__final :deep([data-testid='confirm-dialog-confirm']) {
  background: var(--danger);
  border-color: var(--danger);
  color: #fff;
}
.sprint-closing__final :deep([data-testid='sprint-close-final']:hover:not(:disabled)),
.sprint-closing__final :deep([data-testid='confirm-dialog-confirm']:hover:not(:disabled)) {
  background: var(--danger);
  filter: brightness(0.92);
}
.sprint-closing__final :deep([data-testid='confirm-dialog']) {
  position: fixed;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);
  z-index: 1001;
  width: min(480px, calc(100vw - 32px));
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  box-shadow: var(--shadow-popover), 0 0 0 100vmax rgba(0, 0, 0, 0.4);
  padding: 20px 22px;
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}
.sprint-closing__final :deep([data-testid='confirm-dialog'] h2) {
  flex-basis: 100%;
  font-size: 17px;
}
.sprint-closing__final :deep([data-testid='confirm-dialog'] ul) {
  flex-basis: 100%;
  margin: 0 0 8px;
  padding-left: 18px;
  color: var(--text-secondary);
  font-size: 13px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.sprint-closing__final :deep([data-testid='confirm-dialog'] [role='alert']) {
  flex-basis: 100%;
}
</style>
