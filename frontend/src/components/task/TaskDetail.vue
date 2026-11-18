<script setup lang="ts">
import { computed, ref } from 'vue'
import { deleteAttachment, replaceAttachment, uploadTaskAttachment } from '../../api/attachments'
import type { TaskDetail, TaskHistory as TaskHistoryData } from '../../api/tasks'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import DeveloperBadge from '../developer/DeveloperBadge.vue'
import { BLOCKED_LABEL, formatDateTime, READY_FOR_WORK_LABEL } from '../display/frenchDisplay'
import { consequencesOf } from '../confirm/sensitiveOperations'
import RichTextView from '../richtext/RichTextView.vue'
import BlockTaskAction from './BlockTaskAction.vue'
import UnblockTaskAction from './UnblockTaskAction.vue'
import TaskComments from './TaskComments.vue'
import TaskHistory from './TaskHistory.vue'

/**
 * Detail of a task (GET /api/tasks/{id}) with its sprint history (GET /api/tasks/{id}/history).
 * The available actions come from `detail.actions` (computed by the API from the task rules); an
 * unavailable action is not rendered. The buttons emit `action` with the action name.
 */
const props = defineProps<{
  detail: TaskDetail
  history: TaskHistoryData
  currentDeveloperId?: number | null
  busy?: boolean
  /** Runs the deletion / archiving (DELETE /api/tasks/{id}); a rejection is shown in the dialog. */
  deleteAction?: (comment: string | null) => Promise<unknown> | unknown
}>()

const emit = defineEmits<{
  action: [name: string]
  unassign: [developerId: number]
  /** An attachment was added, replaced or deleted: the detail must be reloaded. */
  attachmentsChanged: []
  /** The task was blocked or unblocked: the detail and the history must be reloaded. */
  blockingChanged: []
}>()

const alreadyAssigned = computed(() => props.currentDeveloperId != null && props.detail.assignees.some((a) => a.id === props.currentDeveloperId))

// The server decides (TaskDeletionRule, TASK 175): "archive" (comment mandatory) or "delete".
const archiving = computed(() => props.detail.actions.delete === 'archive')
const deletionComment = ref('')
const deletionDisabled = computed(() => archiving.value && deletionComment.value.trim() === '')

async function confirmDeletion(): Promise<void> {
  await props.deleteAction?.(archiving.value ? deletionComment.value.trim() : null)
}

// Direct attachments (TASK 087): each new file is confirmed in a ConfirmedAction dialog.
const alwaysConfirmed = (): boolean => true
const newFile = ref<File | null>(null)
const replacementFiles = ref<Record<number, File | undefined>>({})

function pickedFile(event: Event): File | null {
  return (event.target as HTMLInputElement).files?.[0] ?? null
}

async function addAttachment(): Promise<void> {
  if (!newFile.value) {
    return
  }
  await uploadTaskAttachment(props.detail.id, newFile.value, { context: 'task', confirm: alwaysConfirmed })
  newFile.value = null
  emit('attachmentsChanged')
}

async function replaceOne(id: number): Promise<void> {
  const file = replacementFiles.value[id]
  if (!file) {
    return
  }
  await replaceAttachment(id, file, { confirm: alwaysConfirmed })
  replacementFiles.value = { ...replacementFiles.value, [id]: undefined }
  emit('attachmentsChanged')
}

async function deleteOne(id: number): Promise<void> {
  await deleteAttachment(id)
  emit('attachmentsChanged')
}

// Share of the required approvals already given (full bar when none is required).
const approvalPercent = computed(() => {
  const required = props.detail.requiredApprovals ?? 0
  return required <= 0 ? 100 : Math.min(100, Math.round((props.detail.approvalCount / required) * 100))
})
const statusLabels = { todo: 'To do', in_progress: 'In progress', done: 'Done' } as const
</script>

<template>
  <article class="task-detail" data-testid="task-detail">
    <header class="task-detail__head card">
      <span class="task-detail__ref">#{{ detail.id }} · {{ detail.project.name }}</span>
      <h2 data-testid="task-detail-title">{{ detail.title }}</h2>
      <p class="task-detail__tags">
        <span class="pill pill--type">{{ detail.type.name }}</span>
        <span v-if="detail.readyForWork" class="pill pill--ready" data-testid="task-detail-ready">{{ READY_FOR_WORK_LABEL }}</span>
        <span v-if="detail.blocked" class="pill pill--blocked" data-testid="task-detail-blocked">{{ BLOCKED_LABEL }}</span>
      </p>
      <div class="task-detail__actions">
        <h3 class="visually-hidden">Actions</h3>
        <button v-if="detail.actions.edit" type="button" data-testid="action-edit" @click="emit('action', 'edit')">Modifier</button>
        <button
          v-for="target in detail.actions.statusTargets"
          :key="target"
          type="button"
          class="btn-primary"
          :data-testid="`action-status-${target}`"
          @click="emit('action', `status-${target}`)"
        >
          Passer en {{ statusLabels[target] }}
        </button>
        <button v-if="detail.actions.assign && !alreadyAssigned" type="button" data-testid="action-assign" :disabled="busy" @click="emit('action', 'assign')">
          M'assigner
        </button>
        <button
          v-if="detail.actions.approve"
          type="button"
          data-testid="action-approve"
          :disabled="busy"
          @click="emit('action', 'approve')"
        >
          Approuver
        </button>
        <button v-if="detail.actions.withdrawApproval" type="button" data-testid="action-withdraw-approval" :disabled="busy" @click="emit('action', 'withdraw-approval')">
          Retirer mon approbation
        </button>
        <BlockTaskAction
          v-if="detail.actions.block"
          :task-id="detail.id"
          :task-title="detail.title"
          trigger-test-id="action-block"
          @blocked="emit('blockingChanged')"
        />
        <UnblockTaskAction
          v-if="detail.actions.unblock"
          :task-id="detail.id"
          :task-title="detail.title"
          :assignees="detail.assignees"
          :current-developer-id="currentDeveloperId"
          @unblocked="emit('blockingChanged')"
        />
        <button v-if="detail.actions.changeTeam" type="button" data-testid="action-change-team" @click="emit('action', 'change-team')">Changer d'équipe</button>
        <ConfirmedAction
          v-if="detail.actions.delete"
          :trigger-label="archiving ? 'Archiver' : 'Supprimer'"
          :title="archiving ? 'Archiver cette tâche ?' : 'Supprimer cette tâche ?'"
          :consequences="consequencesOf(archiving ? 'archive' : 'delete', { taskTitle: detail.title })"
          :confirm-label="archiving ? 'Archiver' : 'Supprimer définitivement'"
          trigger-test-id="action-delete"
          :confirm-disabled="deletionDisabled"
          :action="confirmDeletion"
          @opened="deletionComment = ''"
        >
          <label v-if="archiving">
            Commentaire (obligatoire)
            <textarea v-model="deletionComment" data-testid="task-deletion-comment" required></textarea>
          </label>
        </ConfirmedAction>
      </div>
    </header>

    <div class="task-detail__body">
      <div class="task-detail__main">
        <section class="card">
          <h3>Description</h3>
          <div class="task-detail__rich" data-testid="task-detail-description"><RichTextView :content="detail.description" /></div>
          <h3>Définition de terminé (DoD)</h3>
          <div class="task-detail__rich" data-testid="task-detail-dod"><RichTextView :content="detail.dod" /></div>
        </section>

        <section class="card">
          <h3>Pièces jointes</h3>
          <ul class="task-detail__list" data-testid="task-detail-attachments">
            <li v-for="attachment in detail.attachments" :key="attachment.id" class="task-detail__attachment">
              <a :href="attachment.url" :data-testid="`task-detail-attachment-${attachment.id}`" download>{{ attachment.originalName }}</a>
              <template v-if="detail.actions.attachments">
                <input
                  type="file"
                  :data-testid="`attachment-replace-file-${attachment.id}`"
                  @change="replacementFiles = { ...replacementFiles, [attachment.id]: pickedFile($event) ?? undefined }"
                />
                <ConfirmedAction
                  trigger-label="Remplacer"
                  title="Remplacer cette pièce jointe ?"
                  :consequences="consequencesOf('anonymization', { fileName: replacementFiles[attachment.id]?.name })"
                  confirm-label="Remplacer"
                  :trigger-test-id="`attachment-replace-${attachment.id}`"
                  :confirm-disabled="!replacementFiles[attachment.id]"
                  :action="() => replaceOne(attachment.id)"
                />
                <ConfirmedAction
                  trigger-label="Supprimer"
                  title="Supprimer cette pièce jointe ?"
                  :consequences="[`Le fichier « ${attachment.originalName} » sera supprimé définitivement.`]"
                  confirm-label="Supprimer"
                  :trigger-test-id="`attachment-delete-${attachment.id}`"
                  :action="() => deleteOne(attachment.id)"
                />
              </template>
            </li>
          </ul>
          <div v-if="detail.actions.attachments" class="task-detail__attachment task-detail__attachment--new">
            <input type="file" data-testid="attachment-add-file" @change="newFile = pickedFile($event)" />
            <ConfirmedAction
              trigger-label="Ajouter"
              title="Ajouter cette pièce jointe ?"
              :consequences="consequencesOf('anonymization', { fileName: newFile?.name })"
              confirm-label="Ajouter"
              trigger-test-id="attachment-add"
              :confirm-disabled="!newFile"
              :action="addAttachment"
            />
          </div>
        </section>

        <div class="card">
          <TaskComments :task-id="detail.id" :comments="detail.comments" :current-developer-id="currentDeveloperId" />
        </div>

        <div class="card">
          <TaskHistory :history="history" />
        </div>
      </div>

      <aside class="task-detail__side">
        <section class="card">
          <h3>Détails</h3>
          <dl>
            <dt>Statut</dt>
            <dd data-testid="task-detail-status">{{ detail.blocked ? 'Blocked' : statusLabels[detail.status] }}</dd>
            <dt>Projet</dt>
            <dd data-testid="task-detail-project">{{ detail.project.name }}</dd>
            <dt>Équipe</dt>
            <dd data-testid="task-detail-team">{{ detail.team.name }}</dd>
            <dt>Type</dt>
            <dd data-testid="task-detail-type">{{ detail.type.name }}</dd>
            <dt>Story points</dt>
            <dd data-testid="task-detail-story-points">{{ detail.storyPoints ?? '-' }}</dd>
          </dl>
        </section>

        <section class="card">
          <h3>Assignés</h3>
          <ul class="task-detail__people" data-testid="task-detail-assignees">
            <li v-for="assignee in detail.assignees" :key="assignee.id" :data-testid="`task-detail-assignee-${assignee.id}`">
              <DeveloperBadge :developer="assignee" />
              <button
                v-if="detail.actions.assign"
                type="button"
                class="btn-ghost"
                :data-testid="`task-detail-unassign-${assignee.id}`"
                :disabled="busy"
                :aria-label="`Retirer ${assignee.name}`"
                @click="emit('unassign', assignee.id)"
              >
                Retirer
              </button>
            </li>
          </ul>
        </section>

        <section class="card">
          <h3>Approbations</h3>
          <div class="task-detail__approvals">
            <span class="task-detail__meter"><span :style="{ width: `${approvalPercent}%` }"></span></span>
            <p data-testid="task-detail-approval-count">{{ detail.approvalCount }} / {{ detail.requiredApprovals ?? '-' }}</p>
          </div>
          <ul class="task-detail__people" data-testid="task-detail-approvals">
            <li v-for="approval in detail.approvals" :key="approval.id" :data-testid="`task-detail-approval-${approval.id}`">
              <DeveloperBadge :developer="approval" />
            </li>
          </ul>
        </section>

        <section class="card">
          <h3>Blocages</h3>
          <ul class="task-detail__list" data-testid="task-detail-blockages">
            <li v-for="blockage in detail.blockages" :key="blockage.id" class="task-detail__blockage" :data-testid="`task-detail-blockage-${blockage.id}`">
              {{ blockage.comment }}
              <small>(<DeveloperBadge :developer="blockage.blockedBy" />, {{ formatDateTime(blockage.blockedAt) }})</small>
              <small v-if="blockage.unblockedAt !== null" :data-testid="`task-detail-blockage-unblocked-${blockage.id}`">
                Débloquée le {{ formatDateTime(blockage.unblockedAt) }}<template v-if="blockage.unblockedBy"> par <DeveloperBadge :developer="blockage.unblockedBy" /></template>
              </small>
            </li>
          </ul>
        </section>
      </aside>
    </div>
  </article>
</template>

<style scoped>
.task-detail {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.task-detail__head {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.task-detail__head h2 {
  margin: 0;
  font-size: 22px;
}
.task-detail__ref {
  font-size: 12px;
  color: var(--text-muted);
}
.task-detail__tags {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  margin: 0;
}
.task-detail__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 8px;
  padding-top: 12px;
  border-top: 1px solid var(--border);
}
.task-detail__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: 16px;
  align-items: start;
}
.task-detail__main,
.task-detail__side {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}
.task-detail .card + .card {
  margin-top: 0;
}
.task-detail :deep(h3) {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-secondary);
  margin: 0 0 8px;
}
.task-detail__rich {
  margin-bottom: 16px;
}
.task-detail__rich:last-child {
  margin-bottom: 0;
}
.task-detail__list,
.task-detail__people {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.task-detail__people li {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.task-detail__people button {
  min-height: 26px;
  font-size: 12px;
  color: var(--text-secondary);
}
.task-detail__attachment {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.task-detail__attachment--new {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid var(--border);
}
.task-detail__approvals {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 8px;
}
.task-detail__approvals p {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
}
.task-detail__meter {
  flex: 1;
  height: 6px;
  border-radius: 999px;
  background: var(--surface-hover);
  overflow: hidden;
}
.task-detail__meter > span {
  display: block;
  height: 100%;
  background: var(--success);
}
.task-detail__blockage {
  font-size: 13px;
  padding: 8px 10px;
  border-radius: var(--radius);
  background: var(--surface-muted);
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.task-detail dl {
  margin: 0;
}

@media (max-width: 1080px) {
  .task-detail__body {
    grid-template-columns: 1fr;
  }
}
</style>
