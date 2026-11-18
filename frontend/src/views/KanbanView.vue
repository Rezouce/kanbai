<script setup lang="ts">
import { inject, nextTick, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import { CURRENT_DEVELOPER_KEY, fetchCurrentDeveloper, SELECTED_TEAM_ID_KEY, type CurrentDeveloper } from '../api/account'
import { fetchTaskDetail, updateTaskStatus, type TaskDetail } from '../api/tasks'
import UnblockTaskAction from '../components/task/UnblockTaskAction.vue'
import { fetchKanban, type KanbanBoard, type KanbanColumn } from '../api/kanban'
import { filtersToRouteQuery, sessionViewFilters, type TaskFilters } from '../api/taskFilters'
import TaskFilterBar from '../components/task/TaskFilterBar.vue'
import DeveloperBadge from '../components/developer/DeveloperBadge.vue'
import { useTaskFilterOptions } from '../components/task/useTaskFilterOptions'
import BlockTaskAction from '../components/task/BlockTaskAction.vue'
import { apiErrorLabel, BLOCKED_LABEL, READY_FOR_WORK_LABEL } from '../components/display/frenchDisplay'

const props = defineProps<{ filters?: Partial<TaskFilters> }>()

const shellTeamId = inject<Ref<number | null> | null>(SELECTED_TEAM_ID_KEY, null)

const viewFilters = ref<TaskFilters>({ ...sessionViewFilters.get('kanban'), teamIds: [] })
const filterOptions = useTaskFilterOptions()

const board = ref<KanbanBoard | null>(null)
const error = ref<string | null>(null)
let loadToken = 0

async function load(): Promise<void> {
  const token = ++loadToken
  const teamId = shellTeamId?.value ?? null
  error.value = null
  if (teamId === null) {
    board.value = null
    return
  }
  try {
    const loaded = await fetchKanban(teamId, props.filters ?? viewFilters.value)
    if (token === loadToken) board.value = loaded
  } catch (e) {
    if (token !== loadToken) return
    board.value = null
    error.value = e instanceof Error ? e.message : 'Impossible de charger le Kanban.'
  }
}

watch([() => shellTeamId?.value ?? null, () => props.filters, viewFilters], load, { immediate: true, deep: true })
watch(viewFilters, (value) => sessionViewFilters.set('kanban', value), { deep: true })

/** Title of a card of the board (quoted in the refusals); undefined when the card is no longer there. */
function cardTitle(taskId: number): string | undefined {
  for (const column of board.value?.columns ?? []) {
    const item = column.items.find((i) => i.id === taskId)
    if (item !== undefined) return item.title
  }
  return undefined
}

function columnOf(status: string): KanbanColumn | undefined {
  return board.value?.columns.find((c) => c.status === status)
}

// Card menu (TASK 107, TASK 187): « ⋯ » button or right click, one menu at a time, Escape closes it
// wherever the focus is (document listener); the first item gets the focus on both openings.
const router = useRouter()
const menuTaskId = ref<number | null>(null)
const blockActions = new Map<number, { open: () => void }>()

// Actions of the open menu come from the server (GET /api/tasks/{id}), not from the card status.
const menuDetail = ref<TaskDetail | null>(null)
const cardErrors = ref<Record<number, string>>({})
let menuToken = 0

function setCardError(taskId: number, message: string | null): void {
  const next = { ...cardErrors.value }
  if (message === null) delete next[taskId]
  else next[taskId] = message
  cardErrors.value = next
}

async function loadMenuDetail(taskId: number): Promise<void> {
  const token = ++menuToken
  menuDetail.value = null
  setCardError(taskId, null)
  try {
    const detail = await fetchTaskDetail(taskId)
    if (token === menuToken && menuTaskId.value === taskId) menuDetail.value = detail
  } catch (e) {
    if (token === menuToken && menuTaskId.value === taskId) {
      setCardError(taskId, apiErrorLabel(e, 'Impossible de charger les actions de la tâche.', cardTitle(taskId)))
    }
  }
}

function openMenu(taskId: number): void {
  menuTaskId.value = taskId
  void loadMenuDetail(taskId)
  void nextTick(() => document.querySelector<HTMLElement>('[data-testid="kanban-card-menu"] [role="menuitem"]')?.focus())
}

// Current developer (as TaskDetailView): provided by the shell, otherwise fetched.
const currentDeveloperId = ref<number | null>(null)
const shellDeveloper = inject<Ref<CurrentDeveloper | null> | null>(CURRENT_DEVELOPER_KEY, null)
if (shellDeveloper) {
  watch(
    shellDeveloper,
    (me) => {
      currentDeveloperId.value = me?.id ?? null
    },
    { immediate: true },
  )
} else {
  fetchCurrentDeveloper()
    .then((me) => {
      currentDeveloperId.value = me?.id ?? null
    })
    .catch(() => {
      currentDeveloperId.value = null
    })
}

async function changeStatus(taskId: number, target: TaskDetail['status']): Promise<void> {
  menuTaskId.value = null
  setCardError(taskId, null)
  try {
    await updateTaskStatus(taskId, target)
    await load()
  } catch (e) {
    setCardError(taskId, apiErrorLabel(e, 'Le changement de statut a échoué.', cardTitle(taskId)))
    // TASK 186: the refusal may come from a stale board (status changed by someone else): reload it.
    await load()
  }
}

const unblockActions = new Map<number, { open: () => void }>()

function setUnblockAction(taskId: number, instance: unknown): void {
  if (instance === null || instance === undefined) {
    unblockActions.delete(taskId)
  } else {
    unblockActions.set(taskId, instance as { open: () => void })
  }
}

function unblockFromMenu(taskId: number): void {
  menuTaskId.value = null
  unblockActions.get(taskId)?.open()
}

function toggleMenu(taskId: number): void {
  if (menuTaskId.value === taskId) {
    menuTaskId.value = null
  } else {
    openMenu(taskId)
  }
}

function closeMenu(): void {
  menuTaskId.value = null
}
function onDocumentKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') menuTaskId.value = null
}
onMounted(() => {
  document.addEventListener('click', closeMenu)
  document.addEventListener('keydown', onDocumentKeydown)
})
onBeforeUnmount(() => {
  document.removeEventListener('click', closeMenu)
  document.removeEventListener('keydown', onDocumentKeydown)
})

function openTask(taskId: number): void {
  menuTaskId.value = null
  void router.push(`/tasks/${taskId}`)
}

function setBlockAction(taskId: number, instance: unknown): void {
  if (instance === null || instance === undefined) {
    blockActions.delete(taskId)
  } else {
    blockActions.set(taskId, instance as { open: () => void })
  }
}

function blockFromMenu(taskId: number): void {
  menuTaskId.value = null
  blockActions.get(taskId)?.open()
}

const STATUS_TITLES: Record<string, string> = { todo: 'To do', in_progress: 'In progress', done: 'Done' }

const COLUMNS = [
  { status: 'todo', title: 'To do' },
  { status: 'in_progress', title: 'In progress' },
  { status: 'done', title: 'Done' },
] as const
</script>

<template>
  <section data-testid="view-kanban">
    <TaskFilterBar v-if="props.filters === undefined" v-model="viewFilters":options="filterOptions" />
    <p v-if="error !== null" role="alert">{{ error }}</p>
    <template v-if="board !== null">
      <p v-if="board.sprint === null" data-testid="kanban-no-sprint">Aucun sprint actif pour cette équipe.</p>
      <template v-else>
        <h2 data-testid="kanban-sprint">{{ board.sprint.name }}</h2>
        <RouterLink
          :to="{ name: 'sprint-meeting', params: { id: board.sprint.id }, query: filtersToRouteQuery(props.filters ?? viewFilters) }"
          data-testid="kanban-meeting-link"
        >Vue réunion</RouterLink>
        <div class="kanban-board">
          <section
            v-for="col in COLUMNS"
            :key="col.status"
            class="kanban-column"
            data-testid="kanban-column"
            :data-status="col.status"
          >
            <h3 data-testid="kanban-column-title">{{ col.title }}</h3>
            <article
              v-for="item in columnOf(col.status)?.items ?? []"
              :key="item.id"
              class="kanban-card"
              :class="{ 'kanban-card--blocked': item.blocked }"
              :data-blocked="item.blocked ? 'true' : 'false'"
              data-testid="kanban-card"
              :data-task-id="item.id"
              @contextmenu.prevent="openMenu(item.id)"
            >
              <span v-if="item.blocked" class="kanban-card__blocked-badge" data-testid="kanban-card-blocked">{{ BLOCKED_LABEL }}</span>
              <strong data-testid="kanban-card-title">{{ item.title }}</strong>
              <RouterLink :to="`/tasks/${item.id}`" data-testid="kanban-card-link">Voir la tâche</RouterLink>
              <div>
                <span data-testid="kanban-card-project">{{ item.project.name }}</span>
                <span data-testid="kanban-card-type">{{ item.type.name }}</span>
              </div>
              <div>
                <span v-for="a in item.assignees" :key="a.id" data-testid="kanban-card-assignee"><DeveloperBadge :developer="a" /></span>
              </div>
              <span v-if="item.storyPoints !== null" data-testid="kanban-card-story-points">{{ item.storyPoints }}</span>
              <span v-if="item.readyForWork && !item.blocked" data-testid="kanban-card-ready">{{ READY_FOR_WORK_LABEL }}</span>
              <button
                type="button"
                data-testid="kanban-card-menu-button"
                :aria-label="`Actions de la tâche ${item.title}`"
                aria-haspopup="menu"
                :aria-expanded="menuTaskId === item.id ? 'true' : 'false'"
                @click.stop="toggleMenu(item.id)"
              >⋯</button>
              <div v-if="menuTaskId === item.id" data-testid="kanban-card-menu" role="menu" @keydown.esc="menuTaskId = null">
                <button type="button" role="menuitem" data-testid="kanban-menu-open" @click="openTask(item.id)">Ouvrir la tâche</button>
                <button v-if="!item.blocked && item.status !== 'done'" type="button" role="menuitem" data-testid="kanban-menu-block" @click="blockFromMenu(item.id)">Bloquer</button>
                <template v-if="menuDetail !== null && menuDetail.id === item.id">
                  <button
                    v-for="target in menuDetail.actions.statusTargets"
                    :key="target"
                    type="button"
                    role="menuitem"
                    :data-testid="`kanban-menu-status-${target}`"
                    @click="changeStatus(item.id, target)"
                  >Passer en {{ STATUS_TITLES[target] }}</button>
                  <button v-if="menuDetail.actions.unblock" type="button" role="menuitem" data-testid="kanban-menu-unblock" @click="unblockFromMenu(item.id)">Débloquer</button>
                </template>
              </div>
              <p v-if="cardErrors[item.id]" data-testid="kanban-card-error" role="alert">{{ cardErrors[item.id] }}</p>
              <UnblockTaskAction
                v-if="item.blocked"
                :ref="(el) => setUnblockAction(item.id, el)"
                :task-id="item.id"
                :task-title="item.title"
                :assignees="menuDetail !== null && menuDetail.id === item.id ? menuDetail.assignees : item.assignees"
                :current-developer-id="currentDeveloperId"
                hide-trigger
                @unblocked="load"
              />
              <BlockTaskAction
                v-if="!item.blocked && item.status !== 'done'"
                :ref="(el) => setBlockAction(item.id, el)"
                :task-id="item.id"
                :task-title="item.title"
                trigger-test-id="kanban-card-block"
                @blocked="load"
              />
            </article>
          </section>
        </div>
      </template>
    </template>
  </section>
</template>

<style scoped>
.kanban-board {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 1rem;
}
.kanban-column {
  background: #f4f5f7;
  border-radius: 6px;
  padding: 0.75rem;
}
.kanban-card {
  background: #fff;
  border: 1px solid #ddd;
  border-radius: 4px;
  padding: 0.5rem;
  margin-top: 0.5rem;
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}
.kanban-card--blocked {
  background: #fdecea;
  border-left: 4px solid #c62828;
}
.kanban-card__blocked-badge {
  align-self: flex-start;
  background: #c62828;
  color: #fff;
  font-weight: 700;
  border-radius: 3px;
  padding: 0 0.4rem;
}
</style>
