<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { fetchCurrentDeveloper } from '../api/account'
import {
  assignSelf,
  fetchTaskDetail,
  fetchTaskHistory,
  unassignDeveloper,
  type Task,
  type TaskDetail as TaskDetailData,
  type TaskHistory,
} from '../api/tasks'
import TaskDetail from '../components/task/TaskDetail.vue'

/**
 * Page de détail d'une tâche (/tasks/:id), partageable par URL. Charge la tâche et son historique
 * de sprints ; les actions proposées viennent de l'API (`detail.actions`). Le câblage des boutons
 * d'action vers l'API est hors périmètre de cette vue.
 */
const route = useRoute()

const detail = ref<TaskDetailData | null>(null)
const history = ref<TaskHistory | null>(null)
const error = ref('')
const actionError = ref('')
const busy = ref(false)
const currentDeveloperId = ref<number | null>(null)
let loadId = 0

async function load(id: number): Promise<void> {
  const current = ++loadId
  detail.value = null
  history.value = null
  error.value = ''
  actionError.value = ''
  try {
    const [loadedDetail, loadedHistory] = await Promise.all([fetchTaskDetail(id), fetchTaskHistory(id)])
    if (current !== loadId) {
      return
    }
    detail.value = loadedDetail
    history.value = loadedHistory
  } catch (e) {
    if (current === loadId) {
      error.value = e instanceof Error ? e.message : 'Impossible de charger la tâche.'
    }
  }
}

async function mutate(request: (taskId: number) => Promise<Task>): Promise<void> {
  const current = detail.value
  if (!current || busy.value) {
    return
  }
  busy.value = true
  const taskId = current.id
  try {
    const updated = await request(taskId)
    if (detail.value?.id === taskId) {
      detail.value = { ...detail.value, assignees: updated.assignees }
      actionError.value = ''
    }
  } catch (e) {
    if (detail.value?.id === taskId) {
      actionError.value = e instanceof Error ? e.message : "L'assignation a échoué."
    }
  } finally {
    busy.value = false
  }
}

function onAction(name: string): void {
  if (name === 'assign') {
    void mutate(assignSelf)
  }
}

function onUnassign(developerId: number): void {
  void mutate((taskId) => unassignDeveloper(taskId, developerId))
}

fetchCurrentDeveloper()
  .then((me) => {
    currentDeveloperId.value = me?.id ?? null
  })
  .catch(() => {
    currentDeveloperId.value = null
  })

watch(
  () => route.params.id,
  (id) => {
    if (route.name !== 'task-detail') {
      return
    }
    const numeric = Number(Array.isArray(id) ? id[0] : id)
    if (Number.isInteger(numeric) && numeric > 0) {
      void load(numeric)
    } else {
      loadId++
      detail.value = null
      history.value = null
      error.value = 'Tâche introuvable.'
    }
  },
  { immediate: true },
)
</script>

<template>
  <section data-testid="view-task-detail">
    <p v-if="error" role="alert">{{ error }}</p>
    <template v-else-if="detail && history">
      <p v-if="actionError" role="alert">{{ actionError }}</p>
      <TaskDetail
        :detail="detail"
        :history="history"
        :current-developer-id="currentDeveloperId"
        :busy="busy"
        @action="onAction"
        @unassign="onUnassign"
      />
    </template>
  </section>
</template>
