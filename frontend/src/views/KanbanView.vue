<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import { CURRENT_DEVELOPER_KEY, fetchCurrentDeveloper, SELECTED_TEAM_ID_KEY, type CurrentDeveloper } from '../api/account'
import { fetchTaskDetail, updateTaskStatus, type TaskDetail } from '../api/tasks'
import UnblockTaskAction from '../components/task/UnblockTaskAction.vue'
import { fetchKanban, type KanbanBoard, type KanbanColumn } from '../api/kanban'
import { filtersToRouteQuery, sessionViewFilters, type TaskFilters } from '../api/taskFilters'
import TaskFilterBar from '../components/task/TaskFilterBar.vue'
import DeveloperBadge from '../components/developer/DeveloperBadge.vue'
import AppIcon from '../components/ui/AppIcon.vue'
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

// Sprint progress shown in the header: story points of the Done column over all the board.
const progress = computed(() => {
  let done = 0
  let total = 0
  for (const column of board.value?.columns ?? []) {
    for (const item of column.items) {
      const points = item.storyPoints ?? 0
      total += points
      if (column.status === 'done') done += points
    }
  }
  return { done, total, percent: total === 0 ? 0 : Math.round((done / total) * 100) }
})

const STATUS_TITLES: Record<string, string> ={ todo: 'To do', in_progress: 'In progress', done: 'Done' }

const COLUMNS = [
  { status: 'todo', title: 'To do' },
  { status: 'in_progress', title: 'In progress' },
  { status: 'done', title: 'Done' },
] as const
</script>

<template>
  <section class="kanban" data-testid="view-kanban">
    <TaskFilterBar v-if="props.filters === undefined" v-model="viewFilters" :options="filterOptions" />
    <p v-if="error !== null" role="alert">{{ error }}</p>
    <template v-if="board !== null">
      <div v-if="board.sprint === null" class="kanban-empty card">
        <span class="kanban-empty__icon"><AppIcon name="sprints" :size="22" /></span>
        <p data-testid="kanban-no-sprint">Aucun sprint actif pour cette équipe.</p>
      </div>
      <template v-else>
        <div class="sprint-head">
          <h2 data-testid="kanban-sprint">{{ board.sprint.name }}</h2>
          <div class="sprint-progress" :title="`${progress.done} / ${progress.total} points terminés`">
            <span class="sprint-progress__bar"><span :style="{ width: `${progress.percent}%` }"></span></span>
            <span class="sprint-progress__label">{{ progress.percent }} %</span>
          </div>
          <span class="sprint-head__points">{{ progress.done }} / {{ progress.total }} pts</span>
          <span class="toolbar__spacer"></span>
          <RouterLink
            class="sprint-head__meeting"
            :to="{ name: 'sprint-meeting', params: { id: board.sprint.id }, query: filtersToRouteQuery(props.filters ?? viewFilters) }"
            data-testid="kanban-meeting-link"
          ><AppIcon name="meeting" />Vue réunion</RouterLink>
        </div>
        <div class="kanban-board">
          <section
            v-for="col in COLUMNS"
            :key="col.status"
            class="kanban-column"
            data-testid="kanban-column"
            :data-status="col.status"
          >
            <header class="kanban-column__head">
              <h3 data-testid="kanban-column-title">{{ col.title }}</h3>
              <span class="kanban-column__count">· {{ columnOf(col.status)?.items.length ?? 0 }}</span>
            </header>
            <article
              v-for="item in columnOf(col.status)?.items ?? []"
              :key="item.id"
              class="kanban-card"
              :class="{ 'kanban-card--blocked': item.blocked, 'kanban-card--done': item.status === 'done' }"
              :data-blocked="item.blocked ? 'true' : 'false'"
              data-testid="kanban-card"
              :data-task-id="item.id"
              @contextmenu.prevent="openMenu(item.id)"
            >
              <span v-if="item.blocked" class="kanban-card__blocked-badge" data-testid="kanban-card-blocked"><AppIcon name="lock" :size="12" />{{ BLOCKED_LABEL }}</span>
              <div class="kanban-card__meta">
                <span class="kanban-card__ref">#{{ item.id }} · <span data-testid="kanban-card-project">{{ item.project.name }}</span></span>
                <span v-if="item.readyForWork && !item.blocked" class="pill pill--ready" data-testid="kanban-card-ready"><AppIcon name="check" :size="12" />{{ READY_FOR_WORK_LABEL }}</span>
                <button
                  type="button"
                  class="kanban-card__menu-button btn-ghost"
                  data-testid="kanban-card-menu-button"
                  :aria-label="`Actions de la tâche ${item.title}`"
                  aria-haspopup="menu"
                  :aria-expanded="menuTaskId === item.id ? 'true' : 'false'"
                  @click.stop="toggleMenu(item.id)"
                >⋯</button>
              </div>
              <strong class="kanban-card__title" data-testid="kanban-card-title">{{ item.title }}</strong>
              <div class="kanban-card__footer">
                <span class="pill pill--type" data-testid="kanban-card-type">{{ item.type.name }}</span>
                <RouterLink class="kanban-card__link" :to="`/tasks/${item.id}`" data-testid="kanban-card-link">Voir la tâche</RouterLink>
                <span class="toolbar__spacer"></span>
                <span v-if="item.storyPoints !== null" class="kanban-card__points"><span data-testid="kanban-card-story-points">{{ item.storyPoints }}</span> pts</span>
                <span class="kanban-card__assignees">
                  <span v-for="a in item.assignees" :key="a.id" data-testid="kanban-card-assignee"><DeveloperBadge :developer="a" compact /></span>
                </span>
              </div>
              <div v-if="menuTaskId === item.id" class="kanban-card__menu" data-testid="kanban-card-menu" role="menu" @keydown.esc="menuTaskId = null">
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
              <div class="kanban-card__actions">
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
              </div>
            </article>
            <p v-if="(columnOf(col.status)?.items.length ?? 0) === 0" class="kanban-column__empty">Aucune tâche</p>
          </section>
        </div>
      </template>
    </template>
  </section>
</template>

<style scoped>
.sprint-head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  margin-bottom: 16px;
}
.sprint-head h2 {
  margin: 0;
  font-size: 20px;
}
.sprint-progress {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 220px;
}
.sprint-progress__bar {
  flex: 1;
  height: 8px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 999px;
  overflow: hidden;
}
.sprint-progress__bar > span {
  display: block;
  height: 100%;
  background: var(--success);
  border-radius: 999px;
}
.sprint-progress__label,
.sprint-head__points {
  font-size: 12px;
  color: var(--text-secondary);
}
.sprint-head__meeting {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 32px;
  padding: 0 12px;
  border: 1px solid var(--border-strong);
  border-radius: var(--radius);
  background: var(--surface);
  color: var(--text);
  font-size: 13px;
  font-weight: 500;
}
.sprint-head__meeting:hover {
  background: var(--surface-hover);
  text-decoration: none;
}

.kanban-board {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
  align-items: start;
}
.kanban-column {
  min-width: 0;
}
.kanban-column__head {
  display: flex;
  align-items: baseline;
  gap: 4px;
  margin-bottom: 10px;
  padding: 0 2px;
}
.kanban-column__head h3 {
  margin: 0;
  font-size: 14px;
}
.kanban-column__count {
  font-size: 13px;
  color: var(--text-muted);
}
.kanban-column__empty {
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-card);
  padding: 18px;
  text-align: center;
  font-size: 12px;
  color: var(--text-muted);
}

.kanban-card {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 8px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card);
  padding: 12px 12px 10px;
  margin-bottom: 10px;
  transition: border-color 0.12s ease;
}
.kanban-card:hover {
  border-color: var(--border-strong);
}
.kanban-card--blocked {
  border-color: var(--danger-border);
}
.kanban-card__blocked-badge {
  display: flex;
  align-items: center;
  gap: 6px;
  margin: -12px -12px 0;
  padding: 5px 12px;
  border-radius: var(--radius-card) var(--radius-card) 0 0;
  background: var(--danger-soft);
  color: var(--danger-text);
  font-size: 12px;
  font-weight: 600;
}
.kanban-card--done {
  background: transparent;
}
.kanban-card--done .kanban-card__title {
  color: var(--text-secondary);
}
.kanban-card__meta {
  display: flex;
  align-items: center;
  gap: 6px;
  min-height: 22px;
}
.kanban-card__ref {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 11px;
  color: var(--text-muted);
}
.kanban-card__menu-button {
  min-height: 22px;
  padding: 0 6px;
  color: var(--text-muted);
  font-size: 16px;
  line-height: 1;
}
.kanban-card__title {
  font-size: 14px;
  font-weight: 600;
  line-height: 1.35;
}
.kanban-card__footer {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 11px;
  color: var(--text-muted);
}
.kanban-card__link {
  font-size: 11px;
}
.kanban-card__points {
  font-weight: 500;
  color: var(--text-secondary);
}
.kanban-card__assignees {
  display: inline-flex;
  padding-left: 6px;
}
.kanban-card__assignees > span {
  margin-left: -6px;
}
.kanban-card__menu {
  position: absolute;
  top: 36px;
  right: 8px;
}
.kanban-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.kanban-card__actions :deep(button[data-testid='kanban-card-block']) {
  min-height: 24px;
  border-color: transparent;
  background: transparent;
  padding: 0 6px;
  font-size: 12px;
  color: var(--text-muted);
}
.kanban-card__actions:not(:has(button, [role='dialog'])) {
  display: none;
}

.kanban-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  padding: 40px;
  color: var(--text-secondary);
}
.kanban-empty__icon {
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: var(--accent-soft);
  color: var(--accent-text);
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

@media (max-width: 960px) {
  .kanban-board {
    grid-template-columns: 1fr;
  }
}
</style>
