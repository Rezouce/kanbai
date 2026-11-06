<script setup lang="ts">
import { computed, ref } from 'vue'
import type { TaskDetail, TaskHistory as TaskHistoryData } from '../../api/tasks'
import ConfirmedAction from '../confirm/ConfirmedAction.vue'
import { consequencesOf } from '../confirm/sensitiveOperations'
import RichTextView from '../richtext/RichTextView.vue'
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
}>()

const alreadyAssigned = computed(() => props.currentDeveloperId != null && props.detail.assignees.some((a) => a.id === props.currentDeveloperId))

// A task that took part in a sprint is archived (comment mandatory), otherwise deleted physically.
const archiving = computed(() => props.history.sprints.length > 0)
const deletionComment = ref('')
const deletionDisabled = computed(() => archiving.value && deletionComment.value.trim() === '')

async function confirmDeletion(): Promise<void> {
  await props.deleteAction?.(archiving.value ? deletionComment.value.trim() : null)
}

const statusLabels = { todo: 'To do', in_progress: 'In progress', done: 'Done' } as const
</script>

<template>
  <article data-testid="task-detail">
    <h2 data-testid="task-detail-title">{{ detail.title }}</h2>
    <p>
      <span v-if="detail.readyForWork" data-testid="task-detail-ready">Ready for work</span>
      <span v-if="detail.blocked" data-testid="task-detail-blocked">Blocked</span>
    </p>

    <dl>
      <dt>Status</dt>
      <dd data-testid="task-detail-status">{{ statusLabels[detail.status] }}</dd>
      <dt>Project</dt>
      <dd data-testid="task-detail-project">{{ detail.project.name }}</dd>
      <dt>Team</dt>
      <dd data-testid="task-detail-team">{{ detail.team.name }}</dd>
      <dt>Type</dt>
      <dd data-testid="task-detail-type">{{ detail.type.name }}</dd>
      <dt>Story points</dt>
      <dd data-testid="task-detail-story-points">{{ detail.storyPoints ?? '-' }}</dd>
    </dl>

    <section>
      <h3>Description</h3>
      <div data-testid="task-detail-description"><RichTextView :content="detail.description" /></div>
      <h3>Definition of done</h3>
      <div data-testid="task-detail-dod"><RichTextView :content="detail.dod" /></div>
    </section>

    <section>
      <h3>Assignees</h3>
      <ul data-testid="task-detail-assignees">
        <li v-for="assignee in detail.assignees" :key="assignee.id" :data-testid="`task-detail-assignee-${assignee.id}`">
          <img v-if="assignee.avatar" :src="assignee.avatar" :alt="assignee.name" width="24" height="24" />
          {{ assignee.name }}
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
      <h3>Approvals</h3>
      <p data-testid="task-detail-approval-count">{{ detail.approvalCount }} / {{ detail.requiredApprovals ?? '-' }}</p>
      <ul data-testid="task-detail-approvals">
        <li v-for="approval in detail.approvals" :key="approval.id" :data-testid="`task-detail-approval-${approval.id}`">
          {{ approval.name }}
        </li>
      </ul>
    </section>

    <section>
      <h3>Blockages</h3>
      <ul data-testid="task-detail-blockages">
        <li v-for="blockage in detail.blockages" :key="blockage.id" :data-testid="`task-detail-blockage-${blockage.id}`">
          {{ blockage.comment }}
          <small>({{ blockage.blockedBy.name }}, {{ blockage.blockedAt }})</small>
          <small v-if="blockage.unblockedAt !== null" :data-testid="`task-detail-blockage-unblocked-${blockage.id}`">
            Unblocked {{ blockage.unblockedAt }}<template v-if="blockage.unblockedBy"> by {{ blockage.unblockedBy.name }}</template>
          </small>
        </li>
      </ul>
    </section>

    <section>
      <h3>Attachments</h3>
      <ul data-testid="task-detail-attachments">
        <li v-for="attachment in detail.attachments" :key="attachment.id">
          <a :href="attachment.url" :data-testid="`task-detail-attachment-${attachment.id}`" download>{{ attachment.originalName }}</a>
        </li>
      </ul>
    </section>

    <TaskComments :task-id="detail.id" :comments="detail.comments" :current-developer-id="currentDeveloperId" />

    <section>
      <h3>Actions</h3>
      <button v-if="detail.actions.edit" type="button" data-testid="action-edit" @click="emit('action', 'edit')">Edit</button>
      <button
        v-for="target in detail.actions.statusTargets"
        :key="target"
        type="button"
        :data-testid="`action-status-${target}`"
        @click="emit('action', `status-${target}`)"
      >
        Move to {{ statusLabels[target] }}
      </button>
      <button v-if="detail.actions.assign && !alreadyAssigned" type="button" data-testid="action-assign" :disabled="busy" @click="emit('action', 'assign')">
        M'assigner
      </button>
      <button v-if="detail.actions.approve" type="button" data-testid="action-approve" @click="emit('action', 'approve')">Approve</button>
      <button v-if="detail.actions.withdrawApproval" type="button" data-testid="action-withdraw-approval" @click="emit('action', 'withdraw-approval')">
        Withdraw approval
      </button>
      <button v-if="detail.actions.block" type="button" data-testid="action-block" @click="emit('action', 'block')">Block</button>
      <button v-if="detail.actions.unblock" type="button" data-testid="action-unblock" @click="emit('action', 'unblock')">Unblock</button>
      <button v-if="detail.actions.changeTeam" type="button" data-testid="action-change-team" @click="emit('action', 'change-team')">Change team</button>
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
