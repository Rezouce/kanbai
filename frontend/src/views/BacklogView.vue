<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import ProjectAutocomplete from '../components/project/ProjectAutocomplete.vue'
import DeveloperBadge from '../components/developer/DeveloperBadge.vue'
import AppIcon from '../components/ui/AppIcon.vue'
import RichTextEditor from '../components/richtext/RichTextEditor.vue'
import { fetchSelectedTeamId, fetchTeams, SELECTED_TEAM_ARCHIVED_KEY, SELECTED_TEAM_ID_KEY, type TeamSummary } from '../api/account'
import { fetchBacklog, moveBacklogTask, type BacklogMoveTarget } from '../api/backlog'
import { closingViolationLabel } from '../components/sprint/closingEntry'
import { apiErrorLabel, BLOCKED_LABEL, READY_FOR_WORK_LABEL } from '../components/display/frenchDisplay'
import SprintTeamSelect from '../components/sprint/SprintTeamSelect.vue'
import SprintTaskSelection from '../components/sprint/SprintTaskSelection.vue'
import SprintPreparation from '../components/sprint/SprintPreparation.vue'
import SprintStartValidation from '../components/sprint/SprintStartValidation.vue'
import SprintCapacityHistory from '../components/sprint/SprintCapacityHistory.vue'
import SprintClosingPreparation from '../components/sprint/SprintClosingPreparation.vue'
import TaskFilterBar from '../components/task/TaskFilterBar.vue'
import { useTaskFilterOptions } from '../components/task/useTaskFilterOptions'
import { sessionViewFilters, type TaskFilters } from '../api/taskFilters'
import ConfirmedAction from '../components/confirm/ConfirmedAction.vue'
import { consequencesOf } from '../components/confirm/sensitiveOperations'
import {
  addTaskToActiveSprint,
  closeSprint,
  fetchSprintCapacityHistory,
  fetchSprintClosing,
  validateSprintClosing,
  type SprintCapacity,
  type SprintClosingEntry,
  type SprintClosingItem,
  fetchSprintTeamOptions,
  prepareSprint,
  selectSprintTasks,
  SprintStartError,
  startSprint,
  validateSprintStart,
  type SprintCapacityCheck,
  type SprintPreparationItem,
  type SprintStartValidation as SprintStartValidationResult,
  type SprintTeamOption,
} from '../api/sprints'
import { fetchTeamTaskTypes } from '../api/taskTypes'
import type { TaskType } from '../api/taskTypes'
import { deleteProject, type Project } from '../api/projects'
import {
  createTask,
  deleteTask,
  updateTask,
  TaskCreationError,
  type CreatedTask,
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
// Archived team selected: consultation mode, no task creation nor sprint start (TASK 150).
const teamArchived = inject<Ref<boolean>>(SELECTED_TEAM_ARCHIVED_KEY, ref(false))
const backlogTeamId = ref<number | null>(null)
// The team filter is not offered here (TASK 157): a restored team value is ignored.
const filters = ref<TaskFilters>({ ...sessionViewFilters.get('backlog'), teamIds: [] })
const filterOptions = useTaskFilterOptions()
let backlogRequest = 0
type BacklogTask = Task & { inActiveSprint?: boolean }
const tasks = ref<BacklogTask[]>([])
const loadError = ref('')
const includeDone = ref(false)
// The Done status shows the Done tasks: it forces includeDone while checked (TASK 158).
const doneStatusChecked = computed(() => filters.value.statuses.includes('done'))
const includeDoneEffective = computed(() => includeDone.value || doneStatusChecked.value)
// Team of the backlog when it has an active sprint (tasks can then be added to it).
const activeSprintTeamId = ref<number | null>(null)
// The shown team has an active sprint: « Terminer sprint » is offered, « Démarrer un sprint » is not.
const backlogTeamHasActiveSprint = computed(
  () => activeSprintTeamId.value !== null && activeSprintTeamId.value === backlogTeamId.value,
)
const sprintStateError = ref('')
const sprintAddMessage = ref('')
const sprintAddError = ref('')

function canAddToSprint(task: BacklogTask): boolean {
  return (
    activeSprintTeamId.value !== null &&
    task.readyForWork &&
    !task.blocked &&
    task.status !== 'done' &&
    task.inActiveSprint !== true
  )
}

// Tasks whose addition to the active sprint is pending: no second request for them.
const sprintAddingIds = ref<Set<number>>(new Set())

async function addToSprint(task: BacklogTask): Promise<void> {
  const teamId = activeSprintTeamId.value
  if (teamId === null || sprintAddingIds.value.has(task.id)) {
    return
  }
  sprintAddMessage.value = ''
  sprintAddError.value = ''
  sprintAddingIds.value = new Set(sprintAddingIds.value).add(task.id)
  try {
    await addTaskToActiveSprint(teamId, task.id)
  } catch (e) {
    sprintAddError.value = apiErrorLabel(e, "L'ajout au sprint a échoué.", task.title)
    return
  } finally {
    const remaining = new Set(sprintAddingIds.value)
    remaining.delete(task.id)
    sprintAddingIds.value = remaining
  }
  sprintAddMessage.value = `La tâche « ${task.title} » a été ajoutée au sprint actif (Not planned).`
  await loadBacklog(backlogTeamId.value)
}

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
// Two-step creation (TASK 113): the first image / file added creates a draft task, which the
// final submission updates (PATCH) and a cancellation deletes.
const draftId = ref<number | null>(null)
// Project created by the draft (answer `projectCreated: true`): deleted again when the creation is cancelled (TASK 197).
const draftCreatedProjectId = ref<number | null>(null)
let draftCreation: Promise<number | null> | null = null
let viewUnmounted = false
let typesRequest = 0

async function loadBacklog(teamId: number | null): Promise<void> {
  const request = ++backlogRequest
  backlogTeamId.value = teamId
  if (teamId === null) {
    tasks.value = []
    activeSprintTeamId.value = null
    sprintStateError.value = ''
    loadError.value = ''
    return
  }
  try {
    // TASK 184: archived teams included, so the sprint of an archived team can be closed.
    let options: SprintTeamOption[] = []
    let stateError = ''
    try {
      options = await fetchSprintTeamOptions({ includeArchived: true })
    } catch {
      stateError = "Impossible de charger l'état du sprint."
    }
    if (request !== backlogRequest) {
      return
    }
    sprintStateError.value = stateError
    activeSprintTeamId.value = options.some((option) => option.id === teamId && option.hasActiveSprint) ? teamId : null
    const backlog = await fetchBacklog<{ items: BacklogTask[] }>(teamId, {
      ...filters.value,
      includeDone: includeDoneEffective.value,
      // The tasks of an active sprint always stay listed, marked « Dans le sprint ».
      includeInActiveSprint: true,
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

// Reordering (TASK 093): only the moved task is sent; the rows are reloaded in the API order.
const moveError = ref('')
const draggedId = ref<number | null>(null)
const menu = ref<{ taskId: number; x: number; y: number; locked: boolean } | null>(null)
const menuElement = ref<HTMLElement | null>(null)
const router = useRouter()

async function move(taskId: number, target: BacklogMoveTarget): Promise<void> {
  moveError.value = ''
  try {
    await moveBacklogTask(taskId, target)
  } catch (e) {
    moveError.value = apiErrorLabel(e, 'Le déplacement a échoué.', tasks.value.find((t) => t.id === taskId)?.title)
  }
  // TASK 186: reload after a success or a refusal (the refusal may come from stale rows), both lists.
  await Promise.all([
    loadBacklog(backlogTeamId.value),
    sprintStep.value === 'selection' && sprintTeamId.value !== null ? loadSprintBacklog(sprintTeamId.value) : Promise.resolve(),
  ])
}

function onDragStart(task: BacklogTask, event: DragEvent): void {
  if (task.inActiveSprint === true) {
    event.preventDefault()
    return
  }
  draggedId.value = task.id
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
    event.dataTransfer.setData('text/plain', String(task.id))
  }
}

function onDragOver(event: DragEvent): void {
  if (draggedId.value !== null) {
    event.preventDefault()
  }
}

function onDrop(target: BacklogTask): void {
  const sourceId = draggedId.value
  draggedId.value = null
  if (sourceId === null || sourceId === target.id) {
    return
  }
  const from = tasks.value.findIndex((task) => task.id === sourceId)
  const to = tasks.value.findIndex((task) => task.id === target.id)
  if (from < 0 || to < 0) {
    return
  }
  void move(sourceId, from > to ? { beforeTaskId: target.id } : { afterTaskId: target.id })
}

function onDragEnd(): void {
  draggedId.value = null
}

function openMenu(task: BacklogTask, event: MouseEvent): void {
  event.preventDefault()
  menu.value = { taskId: task.id, x: event.clientX, y: event.clientY, locked: task.inActiveSprint === true }
}

// « ⋯ » button (keyboard and mouse): toggles the same menu, placed under the button.
function toggleMenu(task: BacklogTask, event: MouseEvent): void {
  if (menu.value?.taskId === task.id) {
    menu.value = null
    return
  }
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  menu.value = { taskId: task.id, x: rect.left, y: rect.bottom, locked: task.inActiveSprint === true }
  void nextTick(() => menuElement.value?.querySelector<HTMLElement>('[role="menuitem"]:not([disabled])')?.focus())
}

function openMenuTask(): void {
  const current = menu.value
  menu.value = null
  if (current !== null) {
    void router.push(`/tasks/${current.taskId}`)
  }
}

function chooseMove(position: 'top' | 'bottom'): void {
  const current = menu.value
  if (current === null || current.locked) {
    return
  }
  menu.value = null
  void move(current.taskId, { position })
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

function closeMenu(): void {
  menu.value = null
}
function onDocumentKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    closeMenu()
  }
}
onMounted(() => {
  document.addEventListener('click', closeMenu)
  document.addEventListener('keydown', onDocumentKeydown)
})
onBeforeUnmount(() => {
  viewUnmounted = true
  // Leaving the page with the form open cancels the creation: the draft is deleted.
  if (draftId.value !== null) {
    const projectId = draftCreatedProjectId.value
    void deleteTask(draftId.value)
      .then(() => deleteDraftProject(projectId))
      .catch(() => undefined)
    draftId.value = null
    draftCreatedProjectId.value = null
  }
  document.removeEventListener('click', closeMenu)
  document.removeEventListener('keydown', onDocumentKeydown)
})

// Set when a team change resets the checkboxes: that change reloads the backlog itself.
let skipFlagReload = false
watch(includeDone, () => {
  if (skipFlagReload) {
    skipFlagReload = false
    return
  }
  void loadBacklog(backlogTeamId.value)
})

function resetBacklogFlags(): void {
  if (includeDone.value) {
    skipFlagReload = true
    includeDone.value = false
  }
}

watch(filters, (value) => {
  sessionViewFilters.set('backlog', value)
  void loadBacklog(backlogTeamId.value)
})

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
  draftId.value = null
  draftCreatedProjectId.value = null
  draftCreation = null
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

async function closeForm(): Promise<void> {
  formOpen.value = false
  // A cancelled creation leaves nothing: the draft (never sprinted) is physically deleted.
  const id = draftId.value
  const projectId = draftCreatedProjectId.value
  draftId.value = null
  draftCreatedProjectId.value = null
  if (id === null) {
    return
  }
  try {
    await deleteTask(id)
  } catch (e) {
    loadError.value = e instanceof Error ? e.message : 'La suppression du brouillon a échoué.'
    return
  }
  await deleteDraftProject(projectId)
}

/** Deletes the project the abandoned draft created, once the draft is gone; any refusal (409: referenced or frozen) is ignored. */
async function deleteDraftProject(projectId: number | null): Promise<void> {
  if (projectId === null) {
    return
  }
  try {
    await deleteProject(projectId)
  } catch {
    // The project stays: it is referenced or frozen, or already gone.
  }
}

/** Creates the draft task once, from the required fields; null when the form is not valid yet. */
async function resolveDraftId(): Promise<number | null> {
  if (draftId.value !== null) {
    return draftId.value
  }
  if (draftCreation === null) {
    const creation = createDraft().finally(() => {
      if (draftCreation === creation) {
        draftCreation = null
      }
    })
    draftCreation = creation
  }
  return draftCreation
}

async function createDraft(): Promise<number | null> {
  formError.value = ''
  if (!validate()) {
    return null
  }
  const points = String(storyPointsText.value ?? '').trim()
  let created: CreatedTask
  try {
    created = await createTask({
      title: title.value.trim(),
      teamId: Number(teamValue.value),
      typeId: Number(typeValue.value),
      ...(pickedProject.value !== null
        ? { projectId: pickedProject.value.id }
        : { projectName: projectText.value.trim() }),
      storyPoints: points === '' ? null : Number(points),
    })
  } catch (e) {
    if (e instanceof TaskCreationError && Object.keys(e.fieldErrors).length > 0) {
      errors.value = e.fieldErrors
    } else {
      formError.value = e instanceof Error ? e.message : 'La création de la tâche a échoué.'
    }
    return null
  }
  if (!formOpen.value || viewUnmounted) {
    // The form was cancelled meanwhile: nothing must stay.
    const projectId = created.projectCreated === true ? created.project.id : null
    void deleteTask(created.id)
      .then(() => deleteDraftProject(projectId))
      .catch(() => undefined)
    return null
  }
  draftId.value = created.id
  draftCreatedProjectId.value = created.projectCreated === true ? created.project.id : null
  return created.id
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
  if (draftCreation !== null) {
    // A draft is being created: wait for it, never create a second task. On failure its error
    // is already shown and the user submits again.
    if ((await draftCreation) === null || !formOpen.value) {
      return
    }
  }
  formError.value = ''
  if (submitting.value || !validate()) {
    return
  }
  const points = String(storyPointsText.value ?? '').trim()
  const teamId = Number(teamValue.value)
  submitting.value = true
  try {
    if (draftId.value !== null) {
      await updateTask(draftId.value, {
        title: title.value.trim(),
        description: description.value,
        dod: dod.value,
        storyPoints: points === '' ? null : Number(points),
      })
      draftId.value = null
    } else {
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
    }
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

// Sprint start (TASK 099): team, task selection, preparation, validations. Starting is TASK 100.
type SprintStep = 'team' | 'selection' | 'preparation' | 'validation'
const sprintStep = ref<SprintStep | null>(null)
const sprintTeamOptions = ref<SprintTeamOption[]>([])
const sprintTeamId = ref<number | null>(null)
const sprintTasks = ref<BacklogTask[]>([])
const sprintPlanned = ref<Record<number, number | null>>({})
// Selection of the server for the last click (TASK 175): selected ids, or the refusal.
const sprintSelectedIds = ref<number[]>([])
const sprintSelectionError = ref<string | null>(null)
let sprintSelectionRequest = 0
const sprintPrepared = ref<SprintPreparationItem<BacklogTask>[]>([])
// totalPlannedStoryPoints of the last sprint-preparation response, and whether a newer one is pending.
const sprintPlannedTotal = ref(0)
const sprintPreparationChecking = ref(false)
const sprintValidated = ref<SprintStartValidationResult<BacklogTask> | null>(null)
// Capacity check of the server for the values entered (last POST sprint-preparation).
const sprintCapacity = ref<SprintCapacityCheck | null>(null)
const sprintError = ref('')
const sprintStartedName = ref('')
const sprintHistory = ref<SprintCapacity[]>([])
const sprintTeamName = computed(() => sprintTeamOptions.value.find((option) => option.id === sprintTeamId.value)?.name ?? '')
// Same rule as the server (SprintStart.php): 1 + the highest number of the closed sprints.
const sprintNextName = computed(
  () => `Sprint ${Math.max(0, ...sprintHistory.value.map((sprint) => sprint.number)) + 1} - ${sprintTeamName.value}`,
)
// The user's confirmation of the capacity warning, only ever given by the user (TASK 192): the box of
// the preparation (kept for the planned total it was given for) or the one of the validation step.
const sprintCapacityConfirmed = ref(false)
const sprintCapacityConfirmedAtPreparation = ref(false)
// Planned total for which the box of the preparation is checked, null = unchecked.
let sprintCapacityConfirmedTotal: number | null = null

function changeSprintPreparationCapacityConfirmed(confirmed: boolean): void {
  sprintCapacityConfirmedTotal = confirmed ? sprintPlannedTotal.value : null
}
// Loading of the capacity history of the chosen team: true once loaded, false on failure.
let sprintHistoryLoad: Promise<boolean> = Promise.resolve(true)
let sprintRequest = 0
// Preparation requests: only the answer of the last one is kept.
let sprintPreparationRequest = 0
// Validation requests: only the answer of the last one is kept; canStart is the one of the server.
let sprintValidationRequest = 0
const sprintServerCanStart = ref(false)
let sprintStarting = false

async function openSprintStart(): Promise<void> {
  sprintError.value = ''
  sprintTeamId.value = null
  sprintTasks.value = []
  sprintPlanned.value = {}
  sprintStep.value = 'team'
  try {
    sprintTeamOptions.value = await fetchSprintTeamOptions()
  } catch (e) {
    sprintTeamOptions.value = []
    sprintError.value = e instanceof Error ? e.message : 'Impossible de charger les équipes.'
  }
}

function clearSprintSelection(): void {
  sprintSelectionRequest++
  sprintSelectedIds.value = []
  sprintSelectionError.value = null
}

/** TASK 175: the selection is the one of the server (SprintSelectionBound), never computed here. */
async function selectSprintBound(taskId: number): Promise<void> {
  const teamId = sprintTeamId.value
  if (teamId === null) {
    return
  }
  const request = ++sprintSelectionRequest
  try {
    const selection = await selectSprintTasks<BacklogTask>(teamId, taskId)
    if (request === sprintSelectionRequest) {
      sprintSelectedIds.value = selection.items.map((task) => task.id)
      sprintSelectionError.value = null
    }
  } catch (e) {
    if (request === sprintSelectionRequest) {
      const title = sprintTasks.value.find((task) => task.id === taskId)?.title ?? `#${taskId}`
      const message = e instanceof Error ? e.message : 'La sélection a été refusée.'
      sprintSelectedIds.value = []
      sprintSelectionError.value = `« ${title} » ne peut pas borner la sélection du sprint : ${message}`
    }
  }
}

async function loadSprintBacklog(teamId: number): Promise<void> {
  clearSprintSelection()
  const request = ++sprintRequest
  try {
    const backlog = await fetchBacklog<{ items: BacklogTask[] }>(teamId)
    if (request === sprintRequest) {
      sprintTasks.value = backlog.items.filter((task) => task.status !== 'done')
      clearSprintSelection()
    }
  } catch (e) {
    if (request === sprintRequest) {
      sprintError.value = e instanceof Error ? e.message : 'Impossible de charger le backlog.'
    }
  }
}

async function chooseSprintTeam(teamId: number): Promise<void> {
  sprintError.value = ''
  sprintTeamId.value = teamId
  sprintPlanned.value = {}
  sprintTasks.value = []
  sprintCapacity.value = null
  sprintHistory.value = []
  sprintCapacityConfirmed.value = false
  sprintCapacityConfirmedAtPreparation.value = false
  sprintCapacityConfirmedTotal = null
  sprintStep.value = 'selection'
  sprintHistoryLoad = fetchSprintCapacityHistory(teamId)
    .then((history) => {
      if (sprintTeamId.value === teamId) {
        sprintHistory.value = history.sprints
      }
      return true
    })
    .catch(() => false)
  await loadSprintBacklog(teamId)
}

async function moveSprintTask(taskId: number, target: BacklogMoveTarget): Promise<void> {
  sprintError.value = ''
  try {
    await moveBacklogTask(taskId, target)
  } catch (e) {
    sprintError.value = apiErrorLabel(e, 'Le déplacement a échoué.', sprintTasks.value.find((t) => t.id === taskId)?.title)
  }
  // TASK 186: reload after a success or a refusal, the selection and the main backlog below it.
  await Promise.all([
    sprintTeamId.value !== null ? loadSprintBacklog(sprintTeamId.value) : Promise.resolve(),
    loadBacklog(backlogTeamId.value),
  ])
}

async function continueToPreparation(taskIds: number[]): Promise<void> {
  if (sprintTeamId.value === null || taskIds.length === 0) {
    return
  }
  sprintError.value = ''
  const teamId = sprintTeamId.value
  if (!(await sprintHistoryLoad)) {
    if (sprintTeamId.value === teamId) {
      sprintError.value = "Impossible de charger l'historique de capacité de l'équipe."
    }
    return
  }
  if (sprintTeamId.value !== teamId) {
    return
  }
  try {
    const preparation = await prepareSprint<BacklogTask>(sprintTeamId.value, taskIds[taskIds.length - 1], sprintPlanned.value)
    sprintPrepared.value = preparation.items
    sprintPlannedTotal.value = preparation.totalPlannedStoryPoints
    sprintPreparationRequest++
    sprintPreparationChecking.value = false
    sprintCapacity.value = preparation.capacity
    sprintCapacityConfirmedTotal = null
    sprintStep.value = 'preparation'
  } catch (e) {
    sprintError.value = apiErrorLabel(e, 'La préparation du sprint a échoué.')
  }
}

async function changeSprintPlanned(planned: Record<number, number | null>): Promise<void> {
  if (sprintTeamId.value === null || sprintPrepared.value.length === 0) {
    return
  }
  const request = ++sprintPreparationRequest
  const boundTaskId = sprintPrepared.value[sprintPrepared.value.length - 1].task.id
  sprintPreparationChecking.value = true
  try {
    const preparation = await prepareSprint<BacklogTask>(sprintTeamId.value, boundTaskId, planned)
    if (request === sprintPreparationRequest) {
      // TASK 175: violations and total of the server (PlannedStoryPoints), never computed here.
      sprintPrepared.value = preparation.items
      sprintPlannedTotal.value = preparation.totalPlannedStoryPoints
      sprintCapacity.value = preparation.capacity
      sprintPreparationChecking.value = false
    }
  } catch (e) {
    if (request === sprintPreparationRequest) {
      sprintPreparationChecking.value = false
      sprintError.value = apiErrorLabel(e, 'La préparation du sprint a échoué.')
    }
  }
}

// The preparation step is mounted again with an unchecked box: nothing is confirmed any more.
function backToSprintPreparation(): void {
  sprintCapacityConfirmedTotal = null
  sprintStep.value = 'preparation'
}

function backToSprintSelection(planned: Record<number, number | null>): void {
  sprintPlanned.value = planned
  sprintStep.value = 'selection'
}

async function continueToValidation(planned: Record<number, number | null>): Promise<void> {
  if (sprintTeamId.value === null) {
    return
  }
  sprintError.value = ''
  sprintPlanned.value = planned
  try {
    const request = ++sprintValidationRequest
    const validation = await validateSprintStart<BacklogTask>(sprintTeamId.value, planned)
    if (request !== sprintValidationRequest) {
      return
    }
    sprintValidated.value = validation
    sprintServerCanStart.value = validation.canStart
    // The confirmation of the preparation holds only for the planned total it was given for.
    const reused =
      validation.capacity.warning &&
      sprintCapacityConfirmedTotal !== null &&
      Math.abs(validation.capacity.plannedStoryPoints - sprintCapacityConfirmedTotal) < 1e-9
    sprintCapacityConfirmedAtPreparation.value = reused
    sprintCapacityConfirmed.value = reused
    sprintStep.value = 'validation'
  } catch (e) {
    sprintError.value = apiErrorLabel(e, 'La validation du sprint a échoué.')
  }
}

/** canStart of the server for the state of the missing story points confirmation (the last answer only). */
async function changeSprintConfirmation(confirmMissingStoryPoints: boolean): Promise<void> {
  const teamId = sprintTeamId.value
  if (teamId === null) {
    return
  }
  const request = ++sprintValidationRequest
  sprintServerCanStart.value = false
  try {
    const validation = await validateSprintStart<BacklogTask>(teamId, sprintPlanned.value, confirmMissingStoryPoints)
    if (request === sprintValidationRequest) {
      sprintServerCanStart.value = validation.canStart
    }
  } catch (e) {
    if (request === sprintValidationRequest) {
      sprintError.value = apiErrorLabel(e, 'La validation du sprint a échoué.')
    }
  }
}

// Rejects on a failure: the confirmation prompt (ConfirmedAction) stays open and shows it.
async function start(confirmMissingStoryPoints: boolean): Promise<void> {
  const teamId = sprintTeamId.value
  if (teamId === null || sprintStarting) {
    return
  }
  sprintError.value = ''
  sprintStartedName.value = ''
  const planned = sprintPlanned.value
  sprintStarting = true
  try {
    const sprint = await startSprint(teamId, planned, confirmMissingStoryPoints, sprintCapacityConfirmed.value)
    sprintStartedName.value = sprint.name
  } catch (e) {
    if (e instanceof SprintStartError && e.code === 'sprint_selection_changed') {
      // TASK 186: the selection is stale: back to the selection step with fresh lists and the API message.
      sprintStep.value = 'selection'
      await Promise.all([loadSprintBacklog(teamId), loadBacklog(backlogTeamId.value)])
      sprintError.value = apiErrorLabel(e, e.message)
      return
    }
    throw new Error(apiErrorLabel(e, 'Le démarrage du sprint a échoué.'))
  } finally {
    sprintStarting = false
  }
  sprintStep.value = null
  await loadBacklog(backlogTeamId.value)
}

function closeSprintStart(): void {
  sprintStep.value = null
}

// Sprint closing (TASK 101): closing page, server check, then the final confirmed closing.
const closing = ref<{ teamId: number; sprintName: string; items: SprintClosingItem<BacklogTask>[] } | null>(null)
const closingEntries = ref<SprintClosingEntry[] | null>(null)
const closingError = ref('')
const closingViolations = ref<string[]>([])
const sprintClosedName = ref('')
/** Incremented at each edit of the closing page (TASK 146): a check answered after an edit is stale. */
let closingRevision = 0

// TASK 175: rule results of the server for the entries displayed (last closing-validation answered).
const closingChecks = ref<{ taskId: number; violations: string[]; storyPointsModified: boolean; revisedTotalStoryPoints: number | null }[] | null>(null)

function checksOf(validation: Awaited<ReturnType<typeof validateSprintClosing<BacklogTask>>>) {
  return validation.items.map((item) => ({
    taskId: item.task.id,
    violations: item.violations,
    storyPointsModified: item.storyPointsModified,
    revisedTotalStoryPoints: item.revisedTotalStoryPoints,
  }))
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
    const validation = await validateSprintClosing<BacklogTask>(closing.value.teamId, entries)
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

async function openClosing(): Promise<void> {
  const teamId = backlogTeamId.value
  if (teamId === null) {
    return
  }
  closingError.value = ''
  closingEntries.value = null
  closingChecks.value = null
  try {
    const page = await fetchSprintClosing<BacklogTask>(teamId)
    closing.value = { teamId, sprintName: page.sprint.name, items: page.items }
  } catch (e) {
    closingError.value = apiErrorLabel(e, 'Impossible de charger la clôture du sprint.')
  }
}

function closeClosing(): void {
  closingRevision++
  closing.value = null
  closingEntries.value = null
  closingChecks.value = null
  closingError.value = ''
  closingViolations.value = []
}

// TASK 186: the closing page and the messages of the previous team do not follow a team change.
function resetTeamState(): void {
  closeClosing()
  sprintAddMessage.value = ''
  sprintAddError.value = ''
  moveError.value = ''
  sprintStartedName.value = ''
  sprintClosedName.value = ''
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
    const validation = await validateSprintClosing<BacklogTask>(closing.value.teamId, entries)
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
function closingConsequences(page: { sprintName: string; items: SprintClosingItem<BacklogTask>[] }): string[] {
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
  sprintClosedName.value = sprint.name
  closing.value = null
  closingEntries.value = null
  await loadBacklog(backlogTeamId.value)
  // A closed sprint is final: the team has no active sprint any more.
  activeSprintTeamId.value = null
}

if (shellTeamId !== null) {
  // The list follows the team selected in the header.
  watch(
    shellTeamId,
    (teamId) => {
      resetBacklogFlags()
      resetTeamState()
      void loadBacklog(teamId)
    },
    { immediate: true },
  )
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
  <section class="backlog" data-testid="view-backlog">
    <div class="toolbar">
      <button v-if="!formOpen && !teamArchived" type="button" class="btn-primary" data-testid="task-create-open" @click="openForm"><AppIcon name="plus" />Nouvelle tâche</button>
      <button v-if="sprintStep === null && !teamArchived && !backlogTeamHasActiveSprint" type="button" data-testid="sprint-start-open" @click="openSprintStart"><AppIcon name="sprints" />Démarrer un sprint</button>
      <button v-if="closing === null && backlogTeamHasActiveSprint" type="button" data-testid="sprint-close-open" @click="openClosing"><AppIcon name="check" />Terminer sprint</button>
      <span class="toolbar__spacer"></span>
      <div class="backlog__toggles">
        <label>
          <input
            type="checkbox"
            data-testid="backlog-include-done"
            :checked="includeDoneEffective"
            :disabled="doneStatusChecked"
            @change="includeDone = ($event.target as HTMLInputElement).checked"
          />
          Afficher les tâches terminées
        </label>
      </div>
    </div>
    <TaskFilterBar v-model="filters" :options="filterOptions" />

    <p v-if="sprintStartedName" class="backlog__notice" data-testid="sprint-started-name">Sprint « {{ sprintStartedName }} » démarré</p>
    <p v-if="sprintStateError" role="alert" data-testid="sprint-state-error">{{ sprintStateError }}</p>
    <p v-if="sprintClosedName" class="backlog__notice" data-testid="sprint-closed">Sprint « {{ sprintClosedName }} » clôturé</p>
    <p v-if="closingError" role="alert" data-testid="sprint-closing-error">{{ closingError }}</p>
    <ul v-if="closingViolations.length > 0" data-testid="sprint-closing-violations">
      <li v-for="violation in closingViolations" :key="violation">{{ violation }}</li>
    </ul>

    <div v-if="closing !== null" class="card backlog__panel" data-testid="sprint-closing-panel">
      <h2>{{ closing.sprintName }}</h2>
      <SprintClosingPreparation
        :items="closing.items.map((entry) => ({ id: entry.task.id, title: entry.task.title, assignees: entry.task.assignees, status: entry.task.status, plannedStoryPoints: entry.plannedStoryPoints, initialTotalStoryPoints: entry.initialTotalStoryPoints }))"
        :checks="closingChecks"
        @back="closeClosing"
        @submit="checkClosing"
        @change="closingEdited"
      />
      <ConfirmedAction
        v-if="closingEntries !== null"
        trigger-label="Terminer sprint"
        trigger-test-id="sprint-close-final"
        title="Terminer le sprint"
        :consequences="closingConsequences(closing)"
        confirm-label="Terminer le sprint"
        :action="finalizeClosing"
      />
    </div>

    <div v-if="sprintStep !== null" class="card backlog__panel" data-testid="sprint-start-panel">
      <p v-if="sprintError" role="alert" data-testid="sprint-start-error">{{ sprintError }}</p>
      <SprintTeamSelect :options="sprintTeamOptions" :model-value="sprintTeamId" @update:model-value="chooseSprintTeam" />
      <SprintCapacityHistory v-if="sprintTeamId !== null" :sprints="sprintHistory" />
      <SprintTaskSelection
        v-if="sprintStep === 'selection'"
        :items="sprintTasks"
        :selected="sprintSelectedIds"
        :error="sprintSelectionError"
        @select="selectSprintBound"
        @move="moveSprintTask"
        @continue="continueToPreparation"
      />
      <SprintPreparation
        v-else-if="sprintStep === 'preparation'"
        :items="sprintPrepared.map((entry) => ({ id: entry.task.id, title: entry.task.title, estimatedStoryPoints: entry.estimatedStoryPoints, plannedStoryPoints: entry.plannedStoryPoints, violation: entry.violation }))"
        :total="sprintPlannedTotal"
        :capacity="sprintCapacity"
        :checking="sprintPreparationChecking"
        @change="changeSprintPlanned"
        @capacity-confirm-change="changeSprintPreparationCapacityConfirmed"
        @back="backToSprintSelection"
        @continue="continueToValidation"
      />
      <SprintStartValidation
        v-else-if="sprintStep === 'validation' && sprintValidated"
        :items="sprintValidated.items.map((entry) => ({ id: entry.task.id, title: entry.task.title, plannedStoryPoints: entry.plannedStoryPoints, violation: entry.violation, plannedViolation: entry.plannedViolation, missingStoryPointsWarning: sprintValidated!.missingStoryPoints.taskIds.includes(entry.task.id), excluded: sprintValidated!.excludedTaskIds.includes(entry.task.id) }))"
        :team-name="sprintTeamName"
        :sprint-name="sprintNextName"
        :capacity="sprintValidated.capacity"
        :can-start="sprintServerCanStart"
        :capacity-confirmed="sprintCapacityConfirmedAtPreparation"
        :start-action="start"
        @back="backToSprintPreparation"
        @confirm-change="changeSprintConfirmation"
        @capacity-confirm-change="sprintCapacityConfirmed = $event"
      />
      <button type="button" data-testid="sprint-start-cancel" @click="closeSprintStart">Annuler le sprint</button>
    </div>

    <form v-if="formOpen" class="card backlog__form form-grid" data-testid="task-create-form" novalidate @submit.prevent="submit">
      <h3 class="span-all">Nouvelle tâche</h3>
      <div class="span-all">
        <label>
          Titre
          <input v-model="title" type="text" data-testid="task-create-title" />
        </label>
        <p v-if="errors.title" role="alert" data-testid="task-create-error-title">{{ errors.title }}</p>
      </div>

      <div data-testid="task-create-project">
        <span>Projet</span>
        <fieldset :disabled="draftId !== null" style="border: 0; margin: 0; padding: 0">
          <ProjectAutocomplete v-model="projectText" @select="pickedProject = $event" />
        </fieldset>
        <p v-if="errors.project" role="alert" data-testid="task-create-error-project">{{ errors.project }}</p>
      </div>

      <div>
        <label>
          Équipe
          <select v-model="teamValue" :disabled="draftId !== null" data-testid="task-create-team">
            <option value="">Choisir une équipe</option>
            <option v-for="team in teams" :key="team.id" :value="String(team.id)">{{ team.name }}</option>
          </select>
        </label>
        <p v-if="errors.team" role="alert" data-testid="task-create-error-team">{{ errors.team }}</p>
      </div>

      <div>
        <label>
          Type
          <select v-model="typeValue" :disabled="draftId !== null" data-testid="task-create-type">
            <option value="">Choisir un type</option>
            <option v-for="type in types" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
          </select>
        </label>
        <p v-if="errors.type" role="alert" data-testid="task-create-error-type">{{ errors.type }}</p>
      </div>

      <div class="span-all backlog__field" data-testid="task-create-description">
        <span>Description</span>
        <RichTextEditor v-model="description" :task-id="draftId" :resolve-task-id="resolveDraftId" />
      </div>

      <div class="span-all backlog__field" data-testid="task-create-dod">
        <span>Definition of done</span>
        <RichTextEditor v-model="dod" attachment-context="dod" :task-id="draftId" :resolve-task-id="resolveDraftId" />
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

      <p v-if="formError" class="span-all" role="alert" data-testid="task-create-error">{{ formError }}</p>

      <div class="span-all form-actions">
        <button type="submit" :disabled="submitting" data-testid="task-create-submit">Créer la tâche</button>
        <button type="button" data-testid="task-create-cancel" @click="closeForm">Annuler</button>
      </div>
    </form>

    <p v-if="loadError" role="alert">{{ loadError }}</p>
    <p v-if="moveError" role="alert" data-testid="backlog-move-error">{{ moveError }}</p>
    <p v-if="sprintAddMessage" role="status" data-testid="backlog-sprint-add-message">{{ sprintAddMessage }}</p>
    <p v-if="sprintAddError" role="alert" data-testid="backlog-sprint-add-error">{{ sprintAddError }}</p>
    <ul v-if="tasks.length > 0" class="backlog-list">
      <li
        v-for="(task, index) in tasks"
        :key="task.id"
        class="backlog-task"
        :class="{ 'backlog-task--blocked': task.blocked, 'backlog-task--locked': task.inActiveSprint === true }"
        data-testid="backlog-task"
        :data-task-id="task.id"
        :draggable="task.inActiveSprint === true ? 'false' : 'true'"
        @dragstart="onDragStart(task, $event)"
        @dragenter="onDragOver"
        @dragover="onDragOver"
        @drop.prevent="onDrop(task)"
        @dragend="onDragEnd"
        @contextmenu="openMenu(task, $event)"
      >
        <span class="backlog-task__grip" aria-hidden="true"><AppIcon :name="task.inActiveSprint === true ? 'lock' : 'grip'" /></span>
        <span class="backlog-task__rank" aria-hidden="true">{{ index + 1 }}</span>
        <div class="backlog-task__main">
          <RouterLink class="backlog-task__title" :to="`/tasks/${task.id}`" data-testid="backlog-task-title">{{ task.title }}</RouterLink>
          <span class="backlog-task__meta">#{{ task.id }} · <span data-testid="backlog-task-project">{{ task.project.name }}</span></span>
          <div class="backlog-task__tags">
            <span class="pill pill--type" data-testid="backlog-task-type">{{ task.type.name }}</span>
            <span v-if="!task.blocked" class="pill" :class="`pill--status-${task.status}`" data-testid="backlog-task-status">{{ STATUS_LABELS[task.status] }}</span>
            <span v-if="task.readyForWork && !task.blocked" class="pill pill--ready" data-testid="backlog-task-ready">{{ READY_FOR_WORK_LABEL }}</span>
            <span v-if="task.blocked" class="pill pill--blocked" data-testid="backlog-task-blocked">{{ BLOCKED_LABEL }}</span>
            <span v-if="task.inActiveSprint === true" class="pill pill--accent" data-testid="backlog-task-in-sprint">Dans le sprint</span>
          </div>
        </div>
        <span class="backlog-task__assignees" data-testid="backlog-task-assignees"><DeveloperBadge v-for="a in task.assignees" :key="a.id" :developer="a" compact /></span>
        <span class="backlog-task__points" :title="'Story points'"><span data-testid="backlog-task-story-points">{{ task.storyPoints ?? '' }}</span></span>
        <button v-if="canAddToSprint(task)" type="button" class="backlog-task__add" data-testid="backlog-add-to-sprint" :disabled="sprintAddingIds.has(task.id)" @click="addToSprint(task)">Ajouter au sprint</button>
        <button
          type="button"
          class="btn-ghost backlog-task__menu-button"
          data-testid="backlog-task-menu-button"
          :aria-label="`Actions de la tâche ${task.title}`"
          aria-haspopup="menu"
          :aria-expanded="menu?.taskId === task.id ? 'true' : 'false'"
          @click.stop="toggleMenu(task, $event)"
        >⋯</button>
      </li>
    </ul>

    <div
      v-if="menu"
      ref="menuElement"
      data-testid="backlog-task-menu"
      role="menu"
      :style="{ position: 'fixed', left: `${menu.x}px`, top: `${menu.y}px` }"
      @keydown.esc="closeMenu"
    >
      <button type="button" role="menuitem" data-testid="backlog-menu-open" @click="openMenuTask">Ouvrir la tâche</button>
      <button type="button" role="menuitem" data-testid="backlog-move-top" :disabled="menu.locked" @click="chooseMove('top')">Mettre en haut du backlog</button>
      <button type="button" role="menuitem" data-testid="backlog-move-bottom" :disabled="menu.locked" @click="chooseMove('bottom')">Mettre à la fin du backlog</button>
    </div>
  </section>
</template>

<style scoped>
.backlog__toggles {
  display: flex;
  gap: 14px;
  flex-wrap: wrap;
}
.backlog__toggles label {
  font-size: 12px;
  color: var(--text-secondary);
}
.backlog__notice {
  color: var(--success-text);
  background: var(--success-soft);
  border-radius: var(--radius);
  padding: 8px 12px;
  font-size: 13px;
}
.backlog__panel,
.backlog__form {
  margin-bottom: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.backlog__form {
  display: grid;
}
.backlog__form h3 {
  margin: 0;
}
.backlog__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 13px;
  color: var(--text-secondary);
}

.backlog-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.backlog-task {
  display: grid;
  grid-template-columns: 16px 22px minmax(0, 1fr) 250px 64px 52px 128px 32px;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  transition: border-color 0.12s ease;
}
.backlog-task:hover {
  border-color: var(--border-strong);
}
.backlog-task--blocked {
  border-color: var(--danger-border);
}
.backlog-task--locked {
  background: var(--surface-muted);
}
.backlog-task__grip {
  color: var(--text-muted);
  cursor: grab;
  display: inline-flex;
}
.backlog-task--locked .backlog-task__grip {
  cursor: not-allowed;
}
.backlog-task__rank {
  font-size: 12px;
  color: var(--text-muted);
  text-align: right;
  font-variant-numeric: tabular-nums;
}
.backlog-task__main {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.backlog-task__title {
  color: var(--text);
  font-weight: 600;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.backlog-task__meta {
  font-size: 11px;
  color: var(--text-muted);
}
.backlog-task__tags {
  display: flex;
  gap: 4px;
  flex-wrap: wrap;
  justify-content: flex-end;
}
.pill--status-in_progress {
  background: var(--accent-soft);
  color: var(--accent-text);
}
.pill--status-done {
  background: var(--surface-hover);
  color: var(--text-muted);
}
.backlog-task__assignees {
  display: inline-flex;
  padding-left: 6px;
}
.backlog-task__assignees > :deep(.developer-badge) {
  margin-left: -6px;
}
.backlog-task__points {
  text-align: center;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
}
.backlog-task__points > span:not(:empty)::after {
  content: ' pts';
  font-weight: 400;
  color: var(--text-muted);
}
.backlog-task__add {
  min-height: 28px;
  font-size: 12px;
}
.backlog-task__menu-button {
  min-height: 28px;
  padding: 0 8px;
  color: var(--text-muted);
  font-size: 16px;
}

@media (max-width: 720px) {
  .backlog-task__rank,
  .backlog-task__assignees,
  .backlog-task__points {
    display: none;
  }
}
</style>
<style scoped>
.backlog-task {
  grid-template-columns: 16px 22px minmax(0, 1fr) 72px 56px 136px 32px;
}
.backlog-task__grip { grid-column: 1; }
.backlog-task__rank { grid-column: 2; }
.backlog-task__main {
  grid-column: 3;
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: 2px 10px;
}
.backlog-task__title { grid-column: 1 / -1; }
.backlog-task__tags { justify-content: flex-start; }
.backlog-task__assignees { grid-column: 4; justify-content: flex-end; }
.backlog-task__points { grid-column: 5; }
.backlog-task__add { grid-column: 6; justify-self: end; }
.backlog-task__menu-button { grid-column: 7; justify-self: end; }
@media (max-width: 720px) {
  .backlog-task {
    grid-template-columns: 16px minmax(0, 1fr) 32px;
  }
  .backlog-task__main { grid-column: 2; }
  .backlog-task__add { grid-column: 2; justify-self: start; }
  .backlog-task__menu-button { grid-column: 3; grid-row: 1; }
}
</style>
