<script setup lang="ts">
import { inject, nextTick, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import { SELECTED_TEAM_ID_KEY } from '../api/account'
import { fetchKanban, type KanbanBoard, type KanbanColumn } from '../api/kanban'
import { filtersToRouteQuery, sessionViewFilters, type TaskFilters } from '../api/taskFilters'
import TaskFilterBar from '../components/task/TaskFilterBar.vue'
import DeveloperBadge from '../components/developer/DeveloperBadge.vue'
import { useTaskFilterOptions } from '../components/task/useTaskFilterOptions'
import BlockTaskAction from '../components/task/BlockTaskAction.vue'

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

function columnOf(status: string): KanbanColumn | undefined {
  return board.value?.columns.find((c) => c.status === status)
}

// Card menu (TASK 107): « ⋯ » button or right click, one menu at a time, Escape closes it.
const router = useRouter()
const menuTaskId = ref<number | null>(null)
const blockActions = new Map<number, { open: () => void }>()

function toggleMenu(taskId: number): void {
  menuTaskId.value = menuTaskId.value === taskId ? null : taskId
  if (menuTaskId.value !== null) {
    void nextTick(() => document.querySelector<HTMLElement>('[data-testid="kanban-card-menu"] [role="menuitem"]')?.focus())
  }
}

function closeMenu(): void {
  menuTaskId.value = null
}
onMounted(() => document.addEventListener('click', closeMenu))
onBeforeUnmount(() => document.removeEventListener('click', closeMenu))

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
              data-testid="kanban-card"
              :data-task-id="item.id"
              @contextmenu.prevent="menuTaskId = item.id"
            >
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
              <span v-if="item.readyForWork && !item.blocked" data-testid="kanban-card-ready">Ready for work</span>
              <span v-if="item.blocked" data-testid="kanban-card-blocked">Blocked</span>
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
              </div>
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
</style>
