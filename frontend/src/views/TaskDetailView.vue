<script setup lang="ts">
import { computed, inject, ref, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import { CURRENT_DEVELOPER_KEY, fetchCurrentDeveloper, fetchTeams, type CurrentDeveloper } from '../api/account'
import { fetchTeamTaskTypes } from '../api/taskTypes'
import {
  approveTask,
  assignSelf,
  changeTaskTeam,
  deleteTask,
  fetchTaskDetail,
  fetchTaskHistory,
  unassignDeveloper,
  updateTaskStatus,
  withdrawTaskApproval,
  type Task,
  type TaskDetail as TaskDetailData,
  type TaskHistory,
} from '../api/tasks'
import { apiErrorLabel } from '../components/display/frenchDisplay'
import TaskDetail from '../components/task/TaskDetail.vue'
import TaskContentEditor from '../components/task/TaskContentEditor.vue'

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
const editing = ref(false)
const deleted = ref(false)
const currentDeveloperId = ref<number | null>(null)
const shellDeveloper = inject<Ref<CurrentDeveloper | null> | null>(CURRENT_DEVELOPER_KEY, null)
let loadId = 0

async function load(id: number): Promise<void> {
  const current = ++loadId
  detail.value = null
  history.value = null
  deleted.value = false
  editing.value = false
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
      detail.value = {
        ...detail.value,
        assignees: updated.assignees,
        updatedAt: updated.updatedAt ?? detail.value.updatedAt,
      }
      actionError.value = ''
    }
  } catch (e) {
    if (detail.value?.id === taskId) {
      actionError.value = apiErrorLabel(e, "L'assignation a échoué.", current.title)
    }
  } finally {
    busy.value = false
  }
}

// Changement d'équipe : dialogue local.
const teamDialogOpen = ref(false)
const teamChoices = ref<{ id: number; name: string }[]>([])
const typeChoices = ref<{ id: number; name: string }[]>([])
const chosenTeamId = ref('')
const chosenTypeId = ref('')
const dialogError = ref('')
const teamBusy = ref(false)
let typesLoadId = 0

const typeRequired = computed(
  () => detail.value !== null && !typeChoices.value.some((type) => type.id === detail.value!.type.id),
)
const canSubmitTeam = computed(
  () => chosenTeamId.value !== '' && !teamBusy.value && (!typeRequired.value || chosenTypeId.value !== ''),
)

async function openTeamDialog(): Promise<void> {
  const current = detail.value
  if (!current) {
    return
  }
  chosenTeamId.value = ''
  chosenTypeId.value = ''
  typeChoices.value = []
  dialogError.value = ''
  teamChoices.value = []
  teamDialogOpen.value = true
  try {
    const teams = await fetchTeams()
    teamChoices.value = teams
      .filter((team) => team.id !== current.team.id && !(team as { archived?: boolean }).archived)
      .map((team) => ({ id: team.id, name: team.name }))
  } catch (e) {
    dialogError.value = e instanceof Error ? e.message : 'Impossible de charger les équipes.'
  }
}

watch(chosenTeamId, async (value) => {
  const current = ++typesLoadId
  chosenTypeId.value = ''
  typeChoices.value = []
  if (value === '') {
    return
  }
  try {
    const types = await fetchTeamTaskTypes(Number(value))
    if (current === typesLoadId) {
      typeChoices.value = types.map((entry) => entry.taskType)
    }
  } catch (e) {
    if (current === typesLoadId) {
      dialogError.value = e instanceof Error ? e.message : 'Impossible de charger les types.'
    }
  }
})

async function submitTeamChange(): Promise<void> {
  const current = detail.value
  if (!current || !canSubmitTeam.value) {
    return
  }
  teamBusy.value = true
  dialogError.value = ''
  try {
    const updated = await changeTaskTeam(
      current.id,
      Number(chosenTeamId.value),
      chosenTypeId.value === '' ? undefined : Number(chosenTypeId.value),
    )
    if (detail.value?.id === current.id) {
      const complete = typeof updated.readyForWork === 'boolean' && 'requiredApprovals' in updated
      if (complete) {
        // The backend recomputes readyForWork and requiredApprovals with the new team's rules.
        const { approvals, comments, attachments, blockages, actions } = detail.value
        detail.value = {
          ...detail.value,
          ...updated,
          backlogPosition: updated.backlogPosition ?? detail.value.backlogPosition,
          updatedAt: updated.updatedAt ?? detail.value.updatedAt,
          approvals,
          comments,
          attachments,
          blockages,
          actions,
        }
      } else {
        const reloaded = await fetchTaskDetail(current.id)
        if (detail.value?.id === current.id) {
          detail.value = reloaded
        }
      }
      teamDialogOpen.value = false
    }
  } catch (e) {
    dialogError.value = apiErrorLabel(e, "Le changement d'équipe a échoué.", current.title)
  } finally {
    teamBusy.value = false
  }
}

// Archive or physical deletion: the API decides and the detail tells it (actions.delete, TASK 175).
async function deleteCurrentTask(comment: string | null): Promise<void> {
  const current = detail.value
  if (!current) {
    return
  }
  const archived = current.actions.delete === 'archive'
  await deleteTask(current.id, comment ?? undefined)
  if (detail.value?.id !== current.id) {
    return
  }
  if (!archived) {
    detail.value = null
    history.value = null
    deleted.value = true
    return
  }
  try {
    const [reloadedDetail, reloadedHistory] = await Promise.all([fetchTaskDetail(current.id), fetchTaskHistory(current.id)])
    if (detail.value?.id === current.id) {
      detail.value = reloadedDetail
      history.value = reloadedHistory
    }
  } catch {
    if (detail.value?.id === current.id) {
      actionError.value = "La tâche a bien été archivée, mais l'affichage n'a pas pu être rafraîchi. Rechargez la page."
    }
  }
}

// Reloads the detail in place (no loading state) after an attachment change.
async function refreshDetail(): Promise<void> {
  const current = detail.value
  if (!current) {
    return
  }
  try {
    const reloaded = await fetchTaskDetail(current.id)
    if (detail.value?.id === current.id) {
      detail.value = { ...reloaded }
    }
  } catch (e) {
    if (detail.value?.id === current.id) {
      actionError.value = apiErrorLabel(e, "L'affichage n'a pas pu être rafraîchi.", current.title)
    }
  }
}

// Reloads the detail and the history in place after a blocking or unblocking.
async function refreshAll(): Promise<void> {
  const current = detail.value
  if (!current) {
    return
  }
  const [reloadedDetail, reloadedHistory] = await Promise.all([fetchTaskDetail(current.id), fetchTaskHistory(current.id)])
  if (detail.value?.id === current.id) {
    // Le détail est copié pour que Vue voie le changement, même si le faux backend renvoie le même objet.
    detail.value = { ...reloadedDetail }
    history.value = { ...reloadedHistory }
  }
}

async function changeStatus(status: Task['status']): Promise<void> {
  const current = detail.value
  if (!current || busy.value) {
    return
  }
  busy.value = true
  let changed = false
  try {
    await updateTaskStatus(current.id, status)
    changed = true
    const [reloaded, reloadedHistory] = await Promise.all([fetchTaskDetail(current.id), fetchTaskHistory(current.id)])
    if (detail.value?.id === current.id) {
      detail.value = reloaded
      history.value = reloadedHistory
      actionError.value = ''
    }
  } catch (e) {
    if (detail.value?.id === current.id) {
      actionError.value = changed
        ? "Le statut a bien été modifié, mais l'affichage n'a pas pu être rafraîchi. Rechargez la page."
        : apiErrorLabel(e, 'Le changement de statut a échoué.', current.title)
    }
  } finally {
    busy.value = false
  }
}

async function changeApproval(request: (taskId: number) => Promise<Task>, fallback: string): Promise<void> {
  const current = detail.value
  if (!current || busy.value) {
    return
  }
  busy.value = true
  try {
    await request(current.id)
    const reloaded = await fetchTaskDetail(current.id)
    if (detail.value?.id === current.id) {
      // Fresh object: the reload must re-render even if the payload is the very same reference.
      detail.value = { ...reloaded }
      actionError.value = ''
    }
  } catch (e) {
    if (detail.value?.id === current.id) {
      actionError.value = apiErrorLabel(e, fallback, current.title)
    }
  } finally {
    busy.value = false
  }
}

// Version conflict: reload the task and remount the editor on the fresh values (it stays open).
const editorKey = ref(0)
async function onEditorReload(): Promise<void> {
  await refreshDetail()
  editorKey.value++
}

// After a save: close the editor and reload the task (Ready for work tag and approvals may change).
async function onEdited(): Promise<void> {
  editing.value = false
  await refreshDetail()
}

function onAction(name: string): void {
  if (name === 'edit') {
    editing.value = true
    return
  }
  if (name === 'approve') {
    void changeApproval(approveTask, "L'approbation a échoué.")
    return
  }
  if (name === 'withdraw-approval') {
    void changeApproval(withdrawTaskApproval, "Le retrait de l'approbation a échoué.")
    return
  }
  if (name.startsWith('status-')) {
    void changeStatus(name.slice('status-'.length) as Task['status'])
  } else if (name === 'assign') {
    void mutate(assignSelf)
  } else if (name === 'change-team') {
    void openTeamDialog()
  }
}

function onUnassign(developerId: number): void {
  void mutate((taskId) => unassignDeveloper(taskId, developerId))
}

// Le shell (App.vue) fournit déjà le développeur courant : pas de second appel à /api/me.
// Sans shell (vue montée seule), on interroge l'API.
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
    <p v-else-if="deleted" role="status" data-testid="task-deleted">La tâche a été supprimée.</p>
    <template v-else-if="detail && history">
      <p v-if="actionError" role="alert">{{ actionError }}</p>
      <TaskDetail
        :detail="detail"
        :history="history"
        :current-developer-id="currentDeveloperId"
        :busy="busy"
        :delete-action="deleteCurrentTask"
        @action="onAction"
        @unassign="onUnassign"
        @attachments-changed="refreshDetail"
        @blocking-changed="refreshAll"
      />
      <TaskContentEditor v-if="editing" :key="`${detail.id}-${editorKey}`" :task="detail" @saved="onEdited" @cancel="editing = false" @reload="onEditorReload" />
      <div v-if="teamDialogOpen" role="dialog" aria-label="Changer d'équipe" data-testid="change-team-dialog">
        <p v-if="dialogError" role="alert">{{ dialogError }}</p>
        <label>
          Nouvelle équipe
          <select v-model="chosenTeamId" data-testid="change-team-team">
            <option value="">Choisir une équipe</option>
            <option v-for="team in teamChoices" :key="team.id" :value="String(team.id)">{{ team.name }}</option>
          </select>
        </label>
        <label v-if="chosenTeamId !== ''">
          Type
          <select v-model="chosenTypeId" data-testid="change-team-type">
            <option value="">{{ typeRequired ? 'Choisir un type' : 'Conserver le type actuel' }}</option>
            <option v-for="type in typeChoices" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
          </select>
        </label>
        <button type="button" data-testid="change-team-submit" :disabled="!canSubmitTeam" @click="submitTeamChange">
          Changer d'équipe
        </button>
        <button type="button" data-testid="change-team-cancel" @click="teamDialogOpen = false">Annuler</button>
      </div>
    </template>
  </section>
</template>
