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

const statusLabels = { todo: 'To do', in_progress: 'In progress', done: 'Done' } as const
</script>

<template>
  <article data-testid="task-detail">
    <h2 data-testid="task-detail-title">{{ detail.title }}</h2>
    <p>
      <span v-if="detail.readyForWork" data-testid="task-detail-ready">{{ READY_FOR_WORK_LABEL }}</span>
      <span v-if="detail.blocked" data-testid="task-detail-blocked">{{ BLOCKED_LABEL }}</span>
    </p>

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

    <section>
      <h3>Description</h3>
      <div data-testid="task-detail-description"><RichTextView :content="detail.description" /></div>
      <h3>Définition de terminé (DoD)</h3>
      <div data-testid="task-detail-dod"><RichTextView :content="detail.dod" /></div>
    </section>

    <section>
      <h3>Assignés</h3>
      <ul data-testid="task-detail-assignees">
        <li v-for="assignee in detail.assignees" :key="assignee.id" :data-testid="`task-detail-assignee-${assignee.id}`">
          <DeveloperBadge :developer="assignee" />
          <button
            v-if="detail.actions.assign"
            type="button"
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

    <section>
      <h3>Approbations</h3>
      <p data-testid="task-detail-approval-count">{{ detail.approvalCount }} / {{ detail.requiredApprovals ?? '-' }}</p>
      <ul data-testid="task-detail-approvals">
        <li v-for="approval in detail.approvals" :key="approval.id" :data-testid="`task-detail-approval-${approval.id}`">
          <DeveloperBadge :developer="approval" />
        </li>
      </ul>
    </section>

    <section>
      <h3>Blocages</h3>
      <ul data-testid="task-detail-blockages">
        <li v-for="blockage in detail.blockages" :key="blockage.id" :data-testid="`task-detail-blockage-${blockage.id}`">
          {{ blockage.comment }}
          <small>(<DeveloperBadge :developer="blockage.blockedBy" />, {{ formatDateTime(blockage.blockedAt) }})</small>
          <small v-if="blockage.unblockedAt !== null" :data-testid="`task-detail-blockage-unblocked-${blockage.id}`">
            Débloquée le {{ formatDateTime(blockage.unblockedAt) }}<template v-if="blockage.unblockedBy"> par <DeveloperBadge :developer="blockage.unblockedBy" /></template>
          </small>
        </li>
      </ul>
    </section>

    <section>
      <h3>Pièces jointes</h3>
      <ul data-testid="task-detail-attachments">
        <li v-for="attachment in detail.attachments" :key="attachment.id">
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
      <div v-if="detail.actions.attachments">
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

    <TaskComments :task-id="detail.id" :comments="detail.comments" :current-developer-id="currentDeveloperId" />

    <section>
      <h3>Actions</h3>
      <button v-if="detail.actions.edit" type="button" data-testid="action-edit" @click="emit('action', 'edit')">Modifier</button>
      <button
        v-for="target in detail.actions.statusTargets"
        :key="target"
        type="button"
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
    </section>

    <TaskHistory :history="history" />
  </article>
</template>
