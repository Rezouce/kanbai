<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { fetchTaskDetail, fetchTaskHistory, type TaskDetail as TaskDetailData, type TaskHistory } from '../api/tasks'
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
let loadId = 0

async function load(id: number): Promise<void> {
  const current = ++loadId
  detail.value = null
  history.value = null
  error.value = ''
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
    <TaskDetail v-else-if="detail && history" :detail="detail" :history="history" />
  </section>
</template>
